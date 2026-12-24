<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign;

use Magento\Sales\Model\Order;
use Magento\Store\Model\Store;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Campaign\OrderContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OrderContextTest extends TestCase
{
    private const array ORDER = ['order_total' => 99.5, 'order_increment_id' => '000000123', 'order_id' => 123];

    /**
     * @param array<string, mixed>|null $expected
     */
    #[DataProvider('orders')]
    public function testWhoTheOrderBelongsTo(
        ?string $customerId,
        ?string $email,
        bool $guestsAllowed,
        ?array $expected
    ): void {
        $store = $this->createStub(Store::class);
        $store->method('getWebsiteId')->willReturn('2');
        $order = $this->createStub(Order::class);
        $order->method('getCustomerId')->willReturn($customerId);
        $order->method('getCustomerEmail')->willReturn($email);
        $order->method('getStoreId')->willReturn('4');
        $order->method('getStore')->willReturn($store);
        $order->method('getBaseGrandTotal')->willReturn('99.5');
        $order->method('getIncrementId')->willReturn('000000123');
        $order->method('getEntityId')->willReturn('123');
        $config = $this->createStub(Config::class);
        $config->method('isGuestCampaignsEnabled')->willReturnMap([[4, $guestsAllowed]]);

        self::assertSame($expected, (new OrderContext($config))->forOrder($order));
    }

    /**
     * @return array<string, array{string|null, string|null, bool, array<string, mixed>|null}>
     */
    public static function orders(): array
    {
        return [
            'customer' => ['42', 'a@example.test', false, ['customer_id' => 42] + self::ORDER],
            'guest, switched off' => [null, 'a@example.test', false, null],
            'guest' => [null, 'a@example.test', true, ['is_guest' => true, 'website_id' => 2] + self::ORDER],
            'guest without an address' => [null, null, true, null],
        ];
    }
}
