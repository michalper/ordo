<?php
declare(strict_types=1);

namespace Ordo\Automation\Observer;

use Magento\Framework\Event\Observer as EventObserver;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order;
use Ordo\Automation\Model\LoyaltyPointsManager;

/**
 * On sales_order_save_after, NOT sales_order_place_after - same reasoning
 * Observer\DispatchOrderPlacedCampaigns' own docblock already gives: a fresh order's entity_id is
 * genuinely unpopulated at sales_order_place_after time for every normal (non-reorder) checkout.
 * The event also fires on every later save, so only the save that creates the order counts (the two
 * checks DispatchOrderPlacedCampaigns explains). Without them any change to an order from before the
 * programme was switched on earned points for it, even canceling it.
 *
 * Points are earned on placement, not later confirmed via invoice/payment capture, and are never
 * reversed if the order is later canceled or refunded - a deliberate v1 simplification, see
 * docs/adr/0044's own Consequences.
 */
class EarnLoyaltyPointsForOrder implements ObserverInterface
{
    public function __construct(
        private readonly LoyaltyPointsManager $loyaltyPointsManager
    ) {
    }

    public function execute(EventObserver $observer): void
    {
        /** @var Order|null $order */
        $order = $observer->getEvent()->getOrder();
        if (!$order || !$order->getCustomerId() || !$order->getEntityId()) {
            return;
        }

        if ($order->getOrigData(OrderInterface::ENTITY_ID) !== null
            || isset($order->getStoredData()[OrderInterface::ENTITY_ID])
        ) {
            return;
        }

        $this->loyaltyPointsManager->earnForOrder(
            (int) $order->getCustomerId(),
            (int) $order->getEntityId(),
            // getBaseGrandTotal(), not getGrandTotal() - getLoyaltyPointsPerDollar() is one flat
            // store-wide rate, not a per-currency one, so a multi-currency/multi-website install
            // would otherwise earn a mismatched number of points depending on which currency a
            // given order happened to be placed in.
            (float) $order->getBaseGrandTotal(),
            (int) $order->getStoreId()
        );
    }
}
