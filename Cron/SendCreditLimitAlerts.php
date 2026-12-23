<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Store\Model\Store;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\ConsentTopic;
use Ordo\Automation\Model\CreditLimitCalculator;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\CustomerStoreFilter;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Model\Cron\ReminderLogStore;
use Ordo\Automation\Model\Cron\StoreSettingGroups;
use Ordo\Automation\Model\CustomerMapBuilder;
use Ordo\Automation\Model\CustomerStoreResolver;
use Ordo\Automation\Model\SalesRepEmailContext;
use Ordo\Automation\Model\TriggerOutcomeLogger;

/**
 * Most systems only react once a customer is already blocked at 100% of their credit limit.
 * This warns proactively at a configurable threshold (default 80%) and again if they cross 100%,
 * each band alerted at most once per cooldown period so a customer sitting at 95% doesn't get
 * emailed every single day.
 */
class SendCreditLimitAlerts
{
    private const string XML_PATH_EMAIL_TEMPLATE = 'ordo_credit_limit_warning';
    private const string REMINDER_LOG_TABLE = 'ordo_credit_limit_alert_log';
    private const int OVER_LIMIT_BAND = 100;

    public function __construct(
        private readonly Config $config,
        private readonly CreditLimitCalculator $creditLimitCalculator,
        private readonly CustomerMapBuilder $customerMapBuilder,
        private readonly ReminderEmailSender $emailSender,
        private readonly ReminderLogStore $reminderLogStore,
        private readonly SalesRepEmailContext $salesRepEmailContext,
        private readonly ConsentManager $consentManager,
        private readonly TriggerOutcomeLogger $triggerOutcomeLogger,
        private readonly CronRunLogger $cronRunLogger,
        private readonly CustomerStoreResolver $customerStoreResolver,
        private readonly StoreSettingGroups $storeSettingGroups,
        private readonly CustomerStoreFilter $customerStoreFilter
    ) {
    }

    public function execute(): void
    {
        $groups = $this->storeSettingGroups->group(
            fn (int $storeId): ?array => $this->config->isCreditLimitAlertEnabled($storeId) ? [
                'warningThreshold' => $this->config->getCreditLimitWarningThreshold($storeId),
                'cooldownDays' => $this->config->getCreditLimitAlertCooldownDays($storeId),
            ] : null
        );
        if ($groups === []) {
            return;
        }

        // Who is over the threshold is decided from the limit and used credit alone, two queries
        // for everyone, before any customer record is loaded: on a store with thousands of
        // credit-limit customers only a handful are over it on a given day.
        $limits = $this->creditLimitCalculator->getCreditLimitsByCustomer();
        // One GROUP BY query for every customer here instead of one query per customer - found via
        // a performance audit, real impact at a few thousand credit-limit customers.
        $usedCreditByCustomer = $this->creditLimitCalculator->getUsedCreditForCustomers(array_keys($limits));

        $sent = 0;
        foreach ($groups as ['storeIds' => $storeIds, 'settings' => $settings]) {
            $groupIds = array_flip($this->customerStoreFilter->keep(array_keys($limits), $storeIds));
            $sent += $this->sendAlerts(
                array_intersect_key($limits, $groupIds),
                $usedCreditByCustomer,
                $settings['warningThreshold'],
                $settings['cooldownDays']
            );
        }

        $this->cronRunLogger->logSummary(sprintf('sent %d credit limit alerts', $sent));
    }

    /**
     * @param array<int, float> $limits
     * @param array<int, float> $usedCreditByCustomer
     * @return int how many alerts were sent
     */
    private function sendAlerts(
        array $limits,
        array $usedCreditByCustomer,
        int $warningThreshold,
        int $cooldownDays
    ): int {
        $sent = 0;
        $candidates = [];
        foreach ($limits as $customerId => $limit) {
            $used = $usedCreditByCustomer[$customerId] ?? 0.0;
            // $limit is always > 0: getCreditLimitsByCustomer() returns only positive limits.
            $utilization = round(($used / $limit) * 100, 2);
            $band = $this->resolveBand($utilization, $warningThreshold);
            if ($band !== null) {
                $candidates[$customerId] = [
                    'limit' => $limit,
                    'used' => $used,
                    'utilization' => $utilization,
                    'band' => $band,
                ];
            }
        }

        $customerIds = array_keys($candidates);
        $customerMap = $this->customerMapBuilder->build($customerIds);
        // One query for the whole batch instead of one hasConsent() call per customer inside the
        // loop below - found via a performance audit, same reasoning as getUsedCreditForCustomers().
        // AccountUpdates, not Promotional - a credit limit alert is about the customer's own
        // account state, see ConsentTopic::AccountUpdates's own docblock.
        $consentByCustomer = $this->consentManager->hasTopicConsentForCustomers(
            $customerIds,
            ConsentChannel::Email,
            ConsentTopic::AccountUpdates
        );
        // Same batching as the two lookups above, for the "already alerted" pre-filter - found
        // via a performance audit. Keyed on (customer_id, threshold_percent) rather than just
        // customer_id: a customer can be alerted again once they cross into a different
        // utilization band within the same cooldown window, so this fetches every (customer,
        // band) pair already alerted within the cooldown up front, not just per-customer.
        $cooldownCutoff = date('Y-m-d H:i:s', (int) strtotime("-{$cooldownDays} days"));
        $alertedRecently = $this->reminderLogStore->fetchExistingIdGroupPairs(
            self::REMINDER_LOG_TABLE,
            'customer_id',
            $customerIds,
            'threshold_percent',
            ['sent_at >= ?' => $cooldownCutoff]
        );

        foreach ($customerIds as $customerId) {
            if (!isset($customerMap[$customerId])) {
                continue;
            }

            $customer = $customerMap[$customerId];
            ['limit' => $limit, 'used' => $used, 'utilization' => $utilization, 'band' => $band]
                = $candidates[$customerId];

            if (isset($alertedRecently[$customerId . ':' . $band])) {
                continue;
            }

            // A customer who opted out of email must never receive this alert, same consent gate
            // every other channel's send action applies before sending anything.
            if (!($consentByCustomer[$customerId] ?? true)) {
                continue;
            }

            try {
                // Claim (log) BEFORE sending, not after - see ReminderLogStore::deleteMatching()'s
                // own docblock: a crash between a successful send and the log write must never
                // cause a duplicate alert next tick, and a genuine send failure rolls the claim
                // back so this customer/band is retried. claim() (not a plain insert()) re-checks
                // the cooldown window atomically - the batched $alertedRecently check above is
                // only a fast pre-filter, not the actual guard against a double-send.
                $claimed = $this->reminderLogStore->claimAndRun(
                    self::REMINDER_LOG_TABLE,
                    $this->alertLogMatchConditions($customerId, $band, $cooldownDays),
                    $this->buildAlertLogRow($customerId, $band, $utilization),
                    function () use ($customer, $utilization, $limit, $used, $band, $customerId): void {
                        $this->sendAlert($customer, $utilization, $limit, $used, $band);
                        $this->triggerOutcomeLogger->logSent(
                            TriggerOutcomeLogger::TRIGGER_CREDIT_LIMIT_ALERT,
                            $customerId
                        );
                    }
                );
            } catch (\Throwable $e) {
                $this->cronRunLogger->logFailure(
                    sprintf('send credit limit alert for customer #%d', $customerId),
                    $e
                );
                continue;
            }

            if ($claimed) {
                $sent++;
            }
        }

        return $sent;
    }

    private function resolveBand(float $utilization, int $warningThreshold): ?int
    {
        if ($utilization >= self::OVER_LIMIT_BAND) {
            return self::OVER_LIMIT_BAND;
        }

        if ($utilization >= $warningThreshold) {
            return $warningThreshold;
        }

        return null;
    }

    /**
     * @return array<string, int|string>
     */
    private function alertLogMatchConditions(int $customerId, int $band, int $cooldownDays): array
    {
        $cutoff = date('Y-m-d H:i:s', (int) strtotime("-{$cooldownDays} days"));

        return [
            'customer_id = ?' => $customerId,
            'threshold_percent = ?' => $band,
            'sent_at >= ?' => $cutoff,
        ];
    }

    private function sendAlert(
        CustomerInterface $customer,
        float $utilization,
        float $limit,
        float $used,
        int $band
    ): void {
        // Limits and used credit are kept in the base currency.
        /** @var Store $store StoreManager always returns the concrete model */
        $store = $this->emailSender->getStore($this->customerStoreResolver->resolveStoreId($customer));
        $currency = $store->getBaseCurrency();
        $this->emailSender->send(
            self::XML_PATH_EMAIL_TEMPLATE,
            array_merge([
                'customer_name' => $customer->getFirstname(),
                'utilization_percent' => $utilization,
                'credit_limit' => $currency->formatTxt($limit),
                'used_credit' => $currency->formatTxt($used),
                'is_over_limit' => $band >= self::OVER_LIMIT_BAND,
                'is_within_limit' => $band < self::OVER_LIMIT_BAND,
            ], $this->salesRepEmailContext->getForLoadedCustomer($customer)),
            $customer->getEmail(),
            $customer->getFirstname(),
            $store
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAlertLogRow(int $customerId, int $band, float $utilization): array
    {
        return [
            'customer_id' => $customerId,
            'threshold_percent' => $band,
            'utilization_percent' => $utilization,
            'sent_at' => date('Y-m-d H:i:s'),
        ];
    }
}
