<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\ResourceModel\MessageLog\Collection;
use Ordo\Automation\Model\ResourceModel\MessageLog\CollectionFactory as MessageLogCollectionFactory;
use Ordo\Automation\Setup\Patch\Data\AddCustomerMaxMessagesPerWindowAttribute;

/**
 * Unified, cross-channel frequency cap - closes the ROADMAP.md Tier 3 "unified suppression/
 * frequency capping across all channels" item. Every Send* campaign action
 * (SendEmail/SendSms/SendWhatsApp/SendPush) checks this before sending, so a customer matching
 * several campaigns in one dispatch tick (or the same campaign repeatedly) can't be emailed,
 * texted, WhatsApp'd, and push-notified back to back with no limit. Deliberately channel-agnostic
 * - counts `ordo_message_log` rows across every channel together, since the whole point is
 * capping total contact volume, not per-channel volume (a customer capped on email shouldn't be
 * able to receive the exact same volume again over SMS a moment later).
 *
 * Opt-in (disabled by default, see Config::isFrequencyCapEnabled()) - this changes existing send
 * behavior for every install upgrading into it, and an admin who's never had a volume complaint
 * shouldn't suddenly have sends silently suppressed the day this ships.
 *
 * Also takes a customer's own self-service preference (the `ordo_max_messages_per_window`
 * customer attribute, set via Api\ConsentPreferencesManagementInterface::
 * setMyMaxMessagesPerWindow() on the storefront "Communication Preferences" page) into account -
 * see docs/adr/0094. Always the TIGHTER of the admin cap and the customer's own value, never the
 * looser - a customer's own preference can only restrict contact, never expand beyond what the
 * admin already allows. It applies on its own when the store has no cap, counted over the same
 * rolling window setting.
 */
class FrequencyCapManager
{
    public function __construct(
        private readonly Config $config,
        private readonly MessageLogCollectionFactory $messageLogCollectionFactory,
        private readonly CustomerRepositoryInterface $customerRepository
    ) {
    }

    public function hasCapacity(int $customerId, ?int $storeId = null): bool
    {
        $limits = array_filter([
            $this->getStoreMaxMessages($storeId),
            $this->getCustomerOwnMaxMessages($customerId),
        ]);
        if ($limits === []) {
            return true;
        }

        return $this->recentMessages($storeId)->addCustomerFilter($customerId)->getSize() < min($limits);
    }

    /**
     * For a guest, who has no customer id and no limit of their own.
     */
    public function hasCapacityForAddress(string $address, ?int $storeId = null): bool
    {
        $limit = $this->getStoreMaxMessages($storeId);

        return $limit === null || $this->recentMessages($storeId)->addToAddressFilter($address)->getSize() < $limit;
    }

    private function recentMessages(?int $storeId): Collection
    {
        $windowHours = $this->config->getFrequencyCapWindowHours($storeId);

        $collection = $this->messageLogCollectionFactory->create();
        $collection->addSentSinceFilter(date('Y-m-d H:i:s', (int) strtotime("-{$windowHours} hours")));
        $collection->addRealSendAttemptFilter();

        return $collection;
    }

    /**
     * Null means the store has no cap. A cap that is on but set to 0 or less is a misconfiguration
     * (or a store that hasn't set it yet) and must not silently block every send, so it counts as
     * no cap too.
     */
    private function getStoreMaxMessages(?int $storeId): ?int
    {
        if (!$this->config->isFrequencyCapEnabled($storeId)) {
            return null;
        }

        $maxMessages = $this->config->getFrequencyCapMaxMessages($storeId);

        return $maxMessages > 0 ? $maxMessages : null;
    }

    /**
     * Null means no preference set (or the customer can't be loaded) - use the admin cap alone.
     * Same "<= 0 means no real cap" treatment the admin-configured value gets above, so a
     * customer who somehow ends up with a zero/negative value stored doesn't silently block
     * every send to themselves forever.
     */
    private function getCustomerOwnMaxMessages(int $customerId): ?int
    {
        try {
            $customer = $this->customerRepository->getById($customerId);
        } catch (\Throwable) {
            return null;
        }

        $attribute = $customer->getCustomAttribute(AddCustomerMaxMessagesPerWindowAttribute::ATTRIBUTE_CODE);
        if ($attribute === null) {
            return null;
        }

        $value = (int) $attribute->getValue();

        return $value > 0 ? $value : null;
    }
}
