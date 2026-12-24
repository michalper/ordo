<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ResourceModel\MessageLog;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Ordo\Automation\Model\ResourceModel\MessageLog\Collection;
use Ordo\Automation\Test\Unit\Model\ResourceModel\AbstractCollectionTestCase;

class CollectionTest extends AbstractCollectionTestCase
{
    public function testConstructWiresModelAndResource(): void
    {
        [$entityFactory, $logger, $fetchStrategy, $eventManager] = $this->makeCollectionDeps();
        $resource = $this->makeResource('ordo_message_log');

        $collection = new Collection($entityFactory, $logger, $fetchStrategy, $eventManager, null, $resource);

        self::assertSame($resource, $collection->getResource());
        self::assertSame('ordo_message_log', $collection->getResource()->getMainTable());
    }

    private function makeCollection(): Collection
    {
        [$entityFactory, $logger, $fetchStrategy, $eventManager] = $this->makeCollectionDeps();
        $fetchStrategy->method('fetchAll')->willReturn([]);
        return new Collection($entityFactory, $logger, $fetchStrategy, $eventManager, null, $this->makeResource());
    }

    /**
     * @see Model\Campaign\FrequencyCapManager::hasCapacity() - these 3 filters are its whole
     * query, chained fluently.
     */
    public function testAddCustomerFilterIsFluent(): void
    {
        $collection = $this->makeCollection();

        self::assertSame($collection, $collection->addCustomerFilter(42));
    }

    public function testAddToAddressFilterIsFluent(): void
    {
        $collection = $this->makeCollection();

        self::assertSame($collection, $collection->addToAddressFilter('guest@example.test'));
    }

    public function testAddSentSinceFilterIsFluent(): void
    {
        $collection = $this->makeCollection();

        self::assertSame($collection, $collection->addSentSinceFilter('2026-01-01 00:00:00'));
    }

    public function testOnlyMessagesThatCouldReachTheCustomerCount(): void
    {
        $conditions = [];
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->createStub(Select::class));
        $connection->method('quoteIdentifier')->willReturnArgument(0);
        $connection->method('prepareSqlCondition')->willReturnCallback(
            static function (mixed $field, mixed $condition) use (&$conditions): string {
                $conditions[] = [$field, $condition];

                return '';
            }
        );
        $resource = $this->createStub(AbstractDb::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getMainTable')->willReturn('ordo_message_log');
        [$entityFactory, $logger, $fetchStrategy, $eventManager] = $this->makeCollectionDeps();
        $collection = new Collection($entityFactory, $logger, $fetchStrategy, $eventManager, null, $resource);

        self::assertSame($collection, $collection->addRealSendAttemptFilter());
        self::assertSame(
            [['status', ['nin' => ['opted_out', 'suppressed', 'failed', 'undelivered']]]],
            $conditions
        );
    }
}
