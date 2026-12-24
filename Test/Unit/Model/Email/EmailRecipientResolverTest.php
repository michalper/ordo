<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Email;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Store\Model\Store;
use Ordo\Automation\Model\CustomerStoreResolver;
use Ordo\Automation\Model\Email\EmailRecipient;
use Ordo\Automation\Model\Email\EmailRecipientResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EmailRecipientResolverTest extends TestCase
{
    private CustomerRepositoryInterface&\PHPUnit\Framework\MockObject\Stub $customers;

    protected function setUp(): void
    {
        $this->customers = $this->createStub(CustomerRepositoryInterface::class);
    }

    public function testACustomerIsWrittenToAtTheirAccountAddress(): void
    {
        $this->customers->method('getById')->willReturnMap([[42, $this->customer()]]);

        self::assertEquals(new EmailRecipient(42, 'jan@example.test', 'Jan', 3), $this->resolver()->forCustomer(42));
    }

    public function testNobodyIsWrittenToWhenTheCustomerIsGone(): void
    {
        $this->customers->method('getById')->willThrowException(new NoSuchEntityException());

        self::assertNull($this->resolver()->forCustomer(42));
    }

    #[DataProvider('guestNames')]
    public function testAGuestIsWrittenToAtTheAddressFromTheOrder(
        ?string $onOrder,
        ?string $onAddress,
        string $expected
    ): void {
        $this->customers->method('get')->willThrowException(new NoSuchEntityException());
        $order = $this->order('guest@example.test', null);
        $order->method('getCustomerFirstname')->willReturn($onOrder);
        if ($onAddress !== null) {
            $address = $this->createStub(Address::class);
            $address->method('getFirstname')->willReturn($onAddress);
            $order->method('getBillingAddress')->willReturn($address);
        }

        self::assertEquals(
            new EmailRecipient(null, 'guest@example.test', $expected, 4, 7),
            $this->resolver($order)->forGuestOrder(7)
        );
    }

    /**
     * @return array<string, array{string|null, string|null, string}>
     */
    public static function guestNames(): array
    {
        return [
            'name on the order' => ['Anna', 'Ola', 'Anna'],
            'name on the billing address' => [null, 'Ola', 'Ola'],
            'no name at all' => [null, null, ''],
        ];
    }

    public function testAGuestWhoHasAnAccountIsTreatedAsThatCustomer(): void
    {
        $this->customers->method('get')->willReturnMap([['jan@example.test', 2, $this->customer()]]);

        self::assertEquals(
            new EmailRecipient(42, 'jan@example.test', 'Jan', 3),
            $this->resolver($this->order('jan@example.test', null))->forGuestOrder(7)
        );
    }

    public function testAnOrderAssignedToACustomerLaterBelongsToThatCustomer(): void
    {
        $this->customers->method('getById')->willReturnMap([[42, $this->customer()]]);

        self::assertEquals(
            new EmailRecipient(42, 'jan@example.test', 'Jan', 3),
            $this->resolver($this->order('old@example.test', '42'))->forGuestOrder(7)
        );
    }

    public function testADeletedOrderHasNobodyToWriteTo(): void
    {
        self::assertNull($this->resolver($this->order(null, null))->forGuestOrder(7));
    }

    private function customer(): CustomerInterface
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getId')->willReturn('42');
        $customer->method('getEmail')->willReturn('jan@example.test');
        $customer->method('getFirstname')->willReturn('Jan');

        return $customer;
    }

    private function order(?string $email, ?string $customerId): Order&\PHPUnit\Framework\MockObject\Stub
    {
        $store = $this->createStub(Store::class);
        $store->method('getWebsiteId')->willReturn('2');
        $order = $this->createStub(Order::class);
        $order->method('getCustomerEmail')->willReturn($email);
        $order->method('getCustomerId')->willReturn($customerId);
        $order->method('getStoreId')->willReturn('4');
        $order->method('getStore')->willReturn($store);

        return $order;
    }

    private function resolver(?Order $order = null): EmailRecipientResolver
    {
        $stores = $this->createStub(CustomerStoreResolver::class);
        $stores->method('resolveStoreId')->willReturn(3);
        $orders = $this->createStub(OrderFactory::class);
        if ($order !== null) {
            $orders->method('create')->willReturn($order);
        }

        $resource = $this->createMock(OrderResource::class);
        $resource->expects(self::exactly($order === null ? 0 : 1))->method('load')->with($order, 7);

        return new EmailRecipientResolver($this->customers, $stores, $orders, $resource);
    }
}
