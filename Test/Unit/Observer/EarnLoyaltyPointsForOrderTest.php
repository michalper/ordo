<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer as EventObserver;
use Magento\Sales\Model\Order;
use Ordo\Automation\Model\LoyaltyPointsManager;
use Ordo\Automation\Observer\EarnLoyaltyPointsForOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EarnLoyaltyPointsForOrderTest extends TestCase
{
    private function makeObserver(Order $order): EventObserver
    {
        $observer = $this->createStub(EventObserver::class);
        $observer->method('getEvent')->willReturn(new Event(['order' => $order]));

        return $observer;
    }

    public function testExecuteEarnsPointsForAnOrderWithACustomer(): void
    {
        $order = $this->createStub(Order::class);
        $order->method('getCustomerId')->willReturn(42);
        $order->method('getEntityId')->willReturn(123);
        // Deliberately different from getBaseGrandTotal() - proves points are earned off the
        // store's own base-currency total, not whatever currency this order happened to be
        // placed in (getLoyaltyPointsPerDollar() is one flat store-wide rate).
        $order->method('getGrandTotal')->willReturn(430.0);
        $order->method('getBaseGrandTotal')->willReturn(99.95);
        $order->method('getStoreId')->willReturn('7');

        $loyaltyPointsManager = $this->createMock(LoyaltyPointsManager::class);
        $loyaltyPointsManager->expects(self::once())->method('earnForOrder')->with(42, 123, 99.95, 7);

        (new EarnLoyaltyPointsForOrder($loyaltyPointsManager))->execute($this->makeObserver($order));
    }

    public function testExecuteDoesNothingWhenOrderHasNoCustomer(): void
    {
        $order = $this->createStub(Order::class);
        $order->method('getCustomerId')->willReturn(null);

        $loyaltyPointsManager = $this->createMock(LoyaltyPointsManager::class);
        $loyaltyPointsManager->expects(self::never())->method('earnForOrder');

        (new EarnLoyaltyPointsForOrder($loyaltyPointsManager))->execute($this->makeObserver($order));
    }

    public function testExecuteDoesNothingWhenOrderHasNoEntityIdYet(): void
    {
        $order = $this->createStub(Order::class);
        $order->method('getCustomerId')->willReturn(42);
        $order->method('getEntityId')->willReturn(null);

        $loyaltyPointsManager = $this->createMock(LoyaltyPointsManager::class);
        $loyaltyPointsManager->expects(self::never())->method('earnForOrder');

        (new EarnLoyaltyPointsForOrder($loyaltyPointsManager))->execute($this->makeObserver($order));
    }

    /**
     * @return array<string, array{0: string|null, 1: array<string, string>}>
     */
    public static function existingOrderProvider(): array
    {
        return [
            'loaded on its own' => ['123', ['entity_id' => '123']],
            'loaded through a collection' => [null, ['entity_id' => '123']],
            'saved again after a load' => ['123', []],
        ];
    }

    /**
     * @param array<string, string> $storedData
     */
    #[DataProvider('existingOrderProvider')]
    public function testALaterSaveOfAnExistingOrderEarnsNothing(?string $origId, array $storedData): void
    {
        $order = $this->createStub(Order::class);
        $order->method('getCustomerId')->willReturn(42);
        $order->method('getEntityId')->willReturn(123);
        $order->method('getOrigData')->willReturnMap([['entity_id', $origId]]);
        $order->method('getStoredData')->willReturn($storedData);

        $loyaltyPointsManager = $this->createMock(LoyaltyPointsManager::class);
        $loyaltyPointsManager->expects(self::never())->method('earnForOrder');

        (new EarnLoyaltyPointsForOrder($loyaltyPointsManager))->execute($this->makeObserver($order));
    }
}
