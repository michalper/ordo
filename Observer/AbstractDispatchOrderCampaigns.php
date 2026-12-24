<?php
declare(strict_types=1);

namespace Ordo\Automation\Observer;

use Magento\Framework\Event\Observer as EventObserver;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Ordo\Automation\Model\Campaign\OrderContext;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;

/**
 * Shared by DispatchOrderPlacedCampaigns and DispatchOrderCanceledCampaigns - see
 * DispatchOrderPlacedCampaigns's own docblock for why this is on sales_order_save_after, not
 * sales_order_place_after.
 */
abstract class AbstractDispatchOrderCampaigns implements ObserverInterface
{
    public function __construct(
        private readonly CampaignDispatchPublisher $campaignDispatchPublisher,
        private readonly OrderContext $orderContext
    ) {
    }

    abstract protected function triggerEventCode(): string;

    /**
     * True by default - overridden only by a subclass wired to an event that can genuinely fire
     * more than once for the exact same real-world occurrence (see
     * DispatchOrderPlacedCampaigns's own override and docblock for why it needs one and
     * DispatchOrderCanceledCampaigns doesn't).
     */
    protected function shouldDispatch(Order $order): bool
    {
        return true;
    }

    public function execute(EventObserver $observer): void
    {
        /** @var Order|null $order */
        $order = $observer->getEvent()->getOrder();
        if (!$order || !$this->shouldDispatch($order)) {
            return;
        }

        $context = $this->orderContext->forOrder($order);
        if ($context !== null) {
            $this->campaignDispatchPublisher->publish($this->triggerEventCode(), $context);
        }
    }
}
