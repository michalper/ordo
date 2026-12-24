<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Email;

use Magento\Newsletter\Model\ResourceModel\Subscriber as SubscriberResource;
use Magento\Newsletter\Model\Subscriber;
use Magento\Newsletter\Model\SubscriberFactory;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\ConsentTopic;

/**
 * A guest has no account to keep consent on, so Magento's own newsletter list answers instead:
 * marketing only for a subscribed address, account updates unless the address unsubscribed.
 */
class GuestEmailConsent
{
    public function __construct(
        private readonly SubscriberFactory $subscriberFactory,
        private readonly SubscriberResource $subscriberResource,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    public function allows(string $email, int $storeId, ConsentTopic $topic): bool
    {
        $status = (int) $this->load($email, $storeId)->getStatus();

        return $topic->defaultsToConsented()
            ? $status !== Subscriber::STATUS_UNSUBSCRIBED
            : $status === Subscriber::STATUS_SUBSCRIBED;
    }

    /**
     * An address that was never on the list is added to it as unsubscribed, so the answer is kept.
     * Saved directly: Subscriber::unsubscribe() would send one more email to someone who just
     * asked for none.
     */
    public function withdraw(string $email, int $storeId): void
    {
        $subscriber = $this->load($email, $storeId);
        if (!$subscriber->getId()) {
            $subscriber->setEmail($email);
            $subscriber->setStoreId($storeId);
        }

        $subscriber->setStatus(Subscriber::STATUS_UNSUBSCRIBED);
        $subscriber->setStatusChanged(true);
        $this->subscriberResource->save($subscriber);
    }

    private function load(string $email, int $storeId): Subscriber
    {
        return $this->subscriberFactory->create()->loadBySubscriberEmail(
            $email,
            (int) $this->storeManager->getStore($storeId)->getWebsiteId()
        );
    }
}
