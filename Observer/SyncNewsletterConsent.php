<?php
declare(strict_types=1);

namespace Ordo\Automation\Observer;

use Magento\Framework\Event\Observer as EventObserver;
use Magento\Framework\Event\ObserverInterface;
use Magento\Newsletter\Model\Subscriber;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\ConsentTopic;
use Psr\Log\LoggerInterface;

/**
 * A customer who joins Magento's newsletter agrees to promotional emails, and one who leaves it
 * takes that back (docs/adr/0159). Waiting for confirmation (double opt-in) is neither: the consent
 * is recorded when the sign-up is confirmed. A channel-wide email opt-out still wins, see
 * ConsentManager::hasTopicConsent().
 *
 * Never lets an error break the newsletter or customer save it runs in.
 */
class SyncNewsletterConsent implements ObserverInterface
{
    public const string SOURCE = 'newsletter';

    public function __construct(
        private readonly Config $config,
        private readonly ConsentManager $consentManager,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(EventObserver $observer): void
    {
        $subscriber = $observer->getEvent()->getData('subscriber');
        if (!$subscriber instanceof Subscriber) {
            return;
        }

        $customerId = $this->toInt($subscriber->getData('customer_id'));
        $status = $this->toInt($subscriber->getData('subscriber_status'));
        $isDecided = in_array($status, [Subscriber::STATUS_SUBSCRIBED, Subscriber::STATUS_UNSUBSCRIBED], true);
        if ($customerId === 0 || !$isDecided) {
            return;
        }

        $statusChanged = $this->toInt($subscriber->getOrigData('subscriber_status')) !== $status;
        $customerChanged = $this->toInt($subscriber->getOrigData('customer_id')) !== $customerId;
        if (!$statusChanged && !$customerChanged) {
            return;
        }

        if (!$this->config->isNewsletterConsentEnabled($this->toInt($subscriber->getData('store_id')))) {
            return;
        }

        try {
            // A guest's old sign-up linked to an account is not a new decision: it must not
            // replace a choice the customer has made in the meantime.
            if (!$statusChanged && $this->hasOwnChoice($customerId)) {
                return;
            }

            $this->consentManager->setTopicConsent(
                $customerId,
                ConsentChannel::Email,
                ConsentTopic::Promotional,
                $status === Subscriber::STATUS_SUBSCRIBED,
                self::SOURCE
            );
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                'Ordo_Automation: could not record the newsletter consent of customer #%d: %s',
                $customerId,
                $e->getMessage()
            ));
        }
    }

    private function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function hasOwnChoice(int $customerId): bool
    {
        $states = $this->consentManager->getTopicConsentStates($customerId, ConsentChannel::Email);

        return isset($states[ConsentTopic::Promotional->value]);
    }
}
