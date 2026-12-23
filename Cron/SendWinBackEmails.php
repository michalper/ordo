<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\ConsentTopic;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\Cron\StoreSettingGroups;
use Ordo\Automation\Model\CustomerMapBuilder;
use Ordo\Automation\Model\CustomerStoreResolver;
use Ordo\Automation\Model\CustomerTagManager;
use Ordo\Automation\Model\TriggerOutcomeLogger;

/**
 * Emails everyone TagInactiveCustomers has tagged "inactive" who hasn't already received a
 * win-back email (tracked as its own tag, so it survives independently of the inactive/active
 * flip-flopping and never sends twice).
 */
class SendWinBackEmails
{
    private const string XML_PATH_EMAIL_TEMPLATE = 'ordo_win_back_email';
    public const TAG_WIN_BACK_SENT = 'win_back_sent';

    /**
     * Customers loaded and sent to per batch. Loading every candidate at once cost ~28 s and
     * ~700 MB for 20k customers, the first run after enabling lifecycle emails on a big store.
     */
    private const int BATCH_SIZE = 500;

    /**
     * Per-run time budget. Customers not reached are still untagged and come first next run.
     */
    private const int RUN_SECONDS = 240;

    public function __construct(
        private readonly Config $config,
        private readonly CustomerTagManager $customerTagManager,
        private readonly CustomerMapBuilder $customerMapBuilder,
        private readonly ReminderEmailSender $emailSender,
        private readonly ConsentManager $consentManager,
        private readonly TriggerOutcomeLogger $triggerOutcomeLogger,
        private readonly CronRunLogger $cronRunLogger,
        private readonly CustomerStoreResolver $customerStoreResolver,
        private readonly RunTimeBudget $runTimeBudget,
        private readonly StoreSettingGroups $storeSettingGroups,
        private readonly CustomerStoreFilter $customerStoreFilter
    ) {
    }

    public function execute(): void
    {
        // On or off is the only setting here, so there is at most one group.
        $groups = $this->storeSettingGroups->group(
            fn (int $storeId): ?array => $this->config->isLifecycleEmailsEnabled($storeId) ? [] : null
        );
        if ($groups === []) {
            return;
        }

        $inactiveIds = $this->customerTagManager->getCustomerIdsWithTag(TagInactiveCustomers::TAG_INACTIVE);
        // One query each for the whole batch instead of one hasTag()/hasConsent() call per
        // candidate below - found via a performance audit, same reasoning as
        // ConsentManager::hasConsentForCustomers(). Already-sent customers are dropped BEFORE
        // loading anyone: nearly every inactive customer has had their one win-back email
        // already, and loading the full customer record for each of them (thousands, every day)
        // only to skip them was the bulk of this cron's cost.
        $alreadySent = array_flip(
            $this->customerTagManager->getCustomerIdsWithTagFromSet($inactiveIds, self::TAG_WIN_BACK_SENT)
        );
        $customerIds = array_values(array_filter(
            $inactiveIds,
            static fn (int $customerId): bool => !isset($alreadySent[$customerId])
        ));
        $customerIds = $this->customerStoreFilter->keep($customerIds, $groups[0]['storeIds']);
        $deadline = $this->runTimeBudget->deadline(self::RUN_SECONDS);
        $sent = 0;
        $outOfTime = false;
        foreach (array_chunk($customerIds, self::BATCH_SIZE) as $batch) {
            $customerMap = null;
            $consentByCustomer = [];

            foreach ($batch as $customerId) {
                // Checked per customer, not per batch: slow sends (an unreachable mail server
                // times out on each) could otherwise keep one batch running far past the budget.
                if ($this->runTimeBudget->isPast($deadline)) {
                    $outOfTime = true;
                    break 2;
                }

                // Loaded on the batch's first customer within the budget, so a run that is out of
                // time never loads a batch it won't send to.
                if ($customerMap === null) {
                    $customerMap = $this->customerMapBuilder->build($batch);
                    // Promotional - a win-back send is a marketing/recovery push, see ConsentTopic::
                    // Promotional's own docblock.
                    $consentByCustomer = $this->consentManager->hasTopicConsentForCustomers(
                        $batch,
                        ConsentChannel::Email,
                        ConsentTopic::Promotional
                    );
                }

                if (!isset($customerMap[$customerId])) {
                    continue;
                }

                // A customer who opted out of email must never receive this marketing email, same
                // consent gate every other channel's send action applies before sending anything.
                if (!($consentByCustomer[$customerId] ?? true)) {
                    continue;
                }

                // Claim (tag) BEFORE sending, not after - a crash between a successful send and the
                // tag write must never cause a resend on the next tick. If the send itself then
                // fails, the tag is removed so this customer is retried next run. addTagIfAbsent()
                // (not addTag()) because this claim must be atomic: two overlapping runs of this
                // cron could otherwise both pass the earlier $alreadySent filter before either claims,
                // sending the same win-back email twice.
                if (!$this->customerTagManager->addTagIfAbsent($customerId, self::TAG_WIN_BACK_SENT)) {
                    continue;
                }

                try {
                    $customer = $customerMap[$customerId];
                    $this->emailSender->send(
                        self::XML_PATH_EMAIL_TEMPLATE,
                        ['customer_name' => $customer->getFirstname()],
                        $customer->getEmail(),
                        $customer->getFirstname(),
                        $this->emailSender->getStore($this->customerStoreResolver->resolveStoreId($customer))
                    );
                    $this->triggerOutcomeLogger->logSent(TriggerOutcomeLogger::TRIGGER_WIN_BACK, $customerId);
                    $sent++;
                } catch (\Throwable $e) {
                    $this->customerTagManager->removeTag($customerId, self::TAG_WIN_BACK_SENT);
                    $this->cronRunLogger->logFailure(
                        sprintf('send win-back email to customer #%d', $customerId),
                        $e
                    );
                }
            }
        }

        $this->cronRunLogger->logSummary(sprintf(
            $outOfTime ? 'sent %d win-back emails, continuing next run' : 'sent %d win-back emails',
            $sent
        ));
    }
}
