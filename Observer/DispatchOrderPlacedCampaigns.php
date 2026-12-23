<?php
declare(strict_types=1);

namespace Ordo\Automation\Observer;

use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order;

/**
 * On sales_order_save_after, NOT sales_order_place_after - moved here after a real CI run showed
 * the 'order_id' published below was always 0, never the real order: a fresh order's entity_id
 * is genuinely unpopulated at sales_order_place_after time for every normal (non-reorder)
 * checkout (see Observer\RecordCampaignOutcome's own docblock, which hit the identical trap for
 * an unrelated reason first). (int) null silently became (int) 0 here instead of throwing, so
 * nothing caught it until CampaignOutcomeLogger::markActed()'s self-exclusion (keyed on this
 * exact order_id) turned out to never match anything in AdminCampaignFunnelReflectsRealSendAndConversionTest.
 *
 * Unlike DispatchOrderCanceledCampaigns (wired to the targeted order_cancel_after, fired once by
 * Order::cancel() itself), sales_order_save_after fires on EVERY subsequent save of the same
 * order too - admin edits, status transitions, invoice/shipment/credit-memo creation, order
 * comments - found during a full-repo /code-review re-publishing 'order_placed' (and running
 * every matching campaign's full action chain again) on every one of those. shouldDispatch()
 * below restricts this to the genuine first save, which takes two checks: origData is only filled
 * by loading, so it is empty on every save of the object that created the order; storedData is
 * filled after each load or save, but AbstractModel::afterSave() refreshes it only after
 * dispatching this event, so here it is still empty on the first save. An order loaded through a
 * collection has only the former.
 */
class DispatchOrderPlacedCampaigns extends AbstractDispatchOrderCampaigns
{
    protected function triggerEventCode(): string
    {
        return 'order_placed';
    }

    protected function shouldDispatch(Order $order): bool
    {
        return $order->getOrigData(OrderInterface::ENTITY_ID) === null
            && !isset($order->getStoredData()[OrderInterface::ENTITY_ID]);
    }
}
