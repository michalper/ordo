<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Observer;

use Magento\Customer\Model\Customer;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Ordo\Automation\Observer\RememberDeletedCustomer;
use PHPUnit\Framework\TestCase;

class RememberDeletedCustomerTest extends TestCase
{
    public function testNotesTheCustomersId(): void
    {
        $customer = $this->createStub(Customer::class);
        $customer->method('getId')->willReturn('42');
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('insertOnDuplicate')
            ->with('pre_ordo_deleted_customer', self::identicalTo(['entity_id' => 42]), ['entity_id']);

        $this->notify($connection, $customer);
    }

    public function testIgnoresAnEventWithoutASavedCustomer(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('insertOnDuplicate');

        $this->notify($connection, null);
        $this->notify($connection, $this->createStub(Customer::class));
    }

    private function notify(AdapterInterface $connection, ?Customer $customer): void
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $table): string => 'pre_' . $table);
        $observer = new Observer();
        $observer->setEvent(new Event(['customer' => $customer]));

        (new RememberDeletedCustomer($resource))->execute($observer);
    }
}
