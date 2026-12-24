<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign;

use Magento\Sales\Model\Order;
use Ordo\Automation\Helper\Config;

/**
 * What a campaign started by an order knows about that order, shared by every order trigger.
 *
 * An order placed without an account starts campaigns only when the store allows it. Its context
 * names the order instead of the guest's email address, so the address isn't copied into queues,
 * waiting steps and retries (docs/adr/0171-campaigns-for-guest-orders.md).
 */
class OrderContext
{
    /** Set only for an order placed without an account. */
    public const string IS_GUEST = 'is_guest';

    /** The website a guest ordered on; a customer's website is read from their account. */
    public const string WEBSITE_ID = 'website_id';

    public function __construct(
        private readonly Config $config
    ) {
    }

    /**
     * @return array<string, mixed>|null null when the order must not start any campaign
     */
    public function forOrder(Order $order): ?array
    {
        $who = $this->who($order);
        $orderId = $order->getEntityId();

        return $who === null ? null : $who + [
            // getBaseGrandTotal(), not getGrandTotal() - Campaign\Condition\OrderTotalAtLeast
            // compares this against one flat admin-configured threshold, not a per-currency one,
            // so a multi-currency/multi-website install would otherwise fire inconsistently
            // depending on which currency a given order happened to be placed in.
            'order_total' => (float) $order->getBaseGrandTotal(),
            'order_increment_id' => $order->getIncrementId(),
            // The real order this exact send's own dispatch is for - Model\CampaignOutcomeLogger
            // ::logSent() excludes it when checking whether the customer already has a LATER
            // order to credit as the conversion, so this order can never spuriously count as its
            // own conversion.
            'order_id' => is_numeric($orderId) ? (int) $orderId : 0,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function who(Order $order): ?array
    {
        if ($order->getCustomerId()) {
            return ['customer_id' => (int) $order->getCustomerId()];
        }

        if (!$order->getCustomerEmail() || !$this->config->isGuestCampaignsEnabled((int) $order->getStoreId())) {
            return null;
        }

        return [
            self::IS_GUEST => true,
            self::WEBSITE_ID => (int) $order->getStore()->getWebsiteId(),
        ];
    }
}
