<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer as EventObserver;
use Magento\Sales\Model\Order;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Campaign\OrderContext;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;
use Ordo\Automation\Observer\DispatchOrderCanceledCampaigns;
use PHPUnit\Framework\TestCase;

class DispatchOrderCanceledCampaignsTest extends TestCase
{
    public function testExecutePublishesForOrderWithCustomer(): void
    {
        $order = $this->createStub(Order::class);
        $order->method('getCustomerId')->willReturn(42);
        // Deliberately different from getBaseGrandTotal() - proves OrderTotalAtLeast's context
        // is built from the base-currency total, not whatever currency this order was placed in.
        $order->method('getGrandTotal')->willReturn(430.0);
        $order->method('getBaseGrandTotal')->willReturn(99.5);
        $order->method('getIncrementId')->willReturn('000000123');
        $order->method('getEntityId')->willReturn(123);

        $event = new Event(['order' => $order]);

        $observer = $this->createStub(EventObserver::class);
        $observer->method('getEvent')->willReturn($event);

        $publisher = $this->createMock(CampaignDispatchPublisher::class);
        $publisher->expects(self::once())->method('publish')->with('order_canceled', [
            'customer_id' => 42,
            'order_total' => 99.5,
            'order_increment_id' => '000000123',
            'order_id' => 123,
        ]);

        (new DispatchOrderCanceledCampaigns($publisher, new OrderContext($this->createStub(Config::class))))->execute($observer);
    }

    public function testExecuteDoesNothingWhenOrderHasNoCustomer(): void
    {
        $order = $this->createStub(Order::class);
        $order->method('getCustomerId')->willReturn(null);

        $event = new Event(['order' => $order]);

        $observer = $this->createStub(EventObserver::class);
        $observer->method('getEvent')->willReturn($event);

        $publisher = $this->createMock(CampaignDispatchPublisher::class);
        $publisher->expects(self::never())->method('publish');

        (new DispatchOrderCanceledCampaigns($publisher, new OrderContext($this->createStub(Config::class))))->execute($observer);
    }
}
