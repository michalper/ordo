<?php
declare(strict_types=1);

namespace Ordo\Automation\Observer;

use Magento\Framework\Event\Observer as EventObserver;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Shipment;
use Ordo\Automation\Model\Campaign\OrderContext;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;

/**
 * Shared by DispatchOrderShippedCampaigns/DispatchOrderRefundedCampaigns - same shape as
 * AbstractDispatchOrderCampaigns (shared by DispatchOrderPlacedCampaigns/
 * DispatchOrderCanceledCampaigns), but for an event whose own event object is a shipment/credit
 * memo, not the order itself - the customer/order-level fields every dispatch context carries
 * come from $subEntity->getOrder(), which both Shipment and Creditmemo expose.
 *
 * isGenuinelyNew() exists for the exact same reason DispatchOrderPlacedCampaigns's own
 * shouldDispatch() override does: sales_order_shipment_save_after/sales_order_creditmemo_save_after
 * fire on EVERY save of the same entity, not just its creation - an admin adding a tracking
 * number to an existing shipment (Order\Shipment\Track\Save) or a comment to an existing credit
 * memo (Order\Creditmemo\AddComment) resaves it, which would otherwise re-dispatch the trigger for
 * a shipment/refund that already fired. Both subclasses check the same way
 * DispatchOrderPlacedCampaigns does - see its docblock.
 */
abstract class AbstractDispatchOrderSubEntityCampaigns implements ObserverInterface
{
    public function __construct(
        private readonly CampaignDispatchPublisher $campaignDispatchPublisher,
        private readonly OrderContext $orderContext
    ) {
    }

    abstract protected function triggerEventCode(): string;

    abstract protected function eventObjectKey(): string;

    abstract protected function isGenuinelyNew(Shipment|Creditmemo $subEntity): bool;

    /**
     * @return array<string, mixed>
     */
    abstract protected function extraContext(Shipment|Creditmemo $subEntity): array;

    public function execute(EventObserver $observer): void
    {
        /** @var Shipment|Creditmemo|null $subEntity */
        $subEntity = $observer->getEvent()->getData($this->eventObjectKey());
        if (!$subEntity || !$this->isGenuinelyNew($subEntity)) {
            return;
        }

        /** @var Order|null $order */
        $order = $subEntity->getOrder();
        $context = $order ? $this->orderContext->forOrder($order) : null;
        if ($context === null) {
            return;
        }

        $this->campaignDispatchPublisher->publish(
            $this->triggerEventCode(),
            array_merge($context, $this->extraContext($subEntity))
        );
    }
}
