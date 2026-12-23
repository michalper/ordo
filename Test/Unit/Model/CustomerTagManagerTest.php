<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\DB\Select;
use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Ordo\Automation\Model\CustomerTagManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

class CustomerTagManagerTest extends TestCase
{
    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('join')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $select->method('having')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();

        return $select;
    }

    public function testAddTagInsertsAndDispatchesWhenNotAlreadyTagged(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchOne')->willReturn(0);
        $connection->expects(self::once())->method('insert');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $eventManager = $this->createMock(EventManagerInterface::class);
        $eventManager->expects(self::once())->method('dispatch')
            ->with('ordo_customer_tag_added', ['customer_id' => 42, 'tag' => 'vip']);

        $manager = new CustomerTagManager($resourceConnection, $eventManager);
        $manager->addTag(42, 'vip');
    }

    public function testAddTagIfAbsentInsertsAndDispatchesWhenNotAlreadyTagged(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('insert')
            ->with('ordo_customer_tag', self::callback(static fn (array $row): bool => $row['customer_id'] === 42 && $row['tag'] === 'vip'));

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $eventManager = $this->createMock(EventManagerInterface::class);
        $eventManager->expects(self::once())->method('dispatch')
            ->with('ordo_customer_tag_added', ['customer_id' => 42, 'tag' => 'vip']);

        $manager = new CustomerTagManager($resourceConnection, $eventManager);
        self::assertTrue($manager->addTagIfAbsent(42, 'vip'));
    }

    /**
     * The actual race this method exists to close: the unique (customer_id, tag) constraint
     * rejects the losing concurrent insert, and that failure must be reported as "already
     * present" (false), not let the exception propagate and abort the caller's whole batch.
     */
    public function testAddTagIfAbsentReturnsFalseAndDoesNotDispatchWhenTheInsertLosesTheUniqueConstraintRace(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('insert')->willThrowException(new DuplicateException());

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $eventManager = $this->createMock(EventManagerInterface::class);
        $eventManager->expects(self::never())->method('dispatch');

        $manager = new CustomerTagManager($resourceConnection, $eventManager);
        self::assertFalse($manager->addTagIfAbsent(42, 'vip'));
    }

    public function testAddTagSkipsWhenAlreadyTagged(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchOne')->willReturn(1);
        $connection->expects(self::never())->method('insert');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $eventManager = $this->createMock(EventManagerInterface::class);
        $eventManager->expects(self::never())->method('dispatch');

        $manager = new CustomerTagManager($resourceConnection, $eventManager);
        $manager->addTag(42, 'vip');
    }

    public function testAddTagsInsertsOnlyTheTagsNotAlreadyPresentAndDispatchesOncePerNewTag(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        // 'vip' already exists for this customer; 'loyal' and 'churn_risk' don't.
        $connection->method('fetchCol')->willReturn(['vip']);
        $connection->expects(self::once())->method('insertMultiple')
            ->with(
                'ordo_customer_tag',
                self::callback(static function (array $rows): bool {
                    $tags = array_column($rows, 'tag');
                    sort($tags);
                    return $tags === ['churn_risk', 'loyal']
                        && $rows[0]['customer_id'] === 42
                        && $rows[1]['customer_id'] === 42;
                })
            );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $eventManager = $this->createMock(EventManagerInterface::class);
        $dispatched = [];
        $eventManager->expects(self::exactly(2))->method('dispatch')
            ->willReturnCallback(function (string $name, array $data) use (&$dispatched): void {
                $dispatched[] = $data['tag'];
            });

        $manager = new CustomerTagManager($resourceConnection, $eventManager);
        $manager->addTags(42, ['vip', 'loyal', 'churn_risk']);

        sort($dispatched);
        self::assertSame(['churn_risk', 'loyal'], $dispatched);
    }

    public function testAddTagsSkipsEntirelyWhenEveryTagIsAlreadyPresent(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturn(['vip', 'loyal']);
        $connection->expects(self::never())->method('insertMultiple');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $eventManager = $this->createMock(EventManagerInterface::class);
        $eventManager->expects(self::never())->method('dispatch');

        $manager = new CustomerTagManager($resourceConnection, $eventManager);
        $manager->addTags(42, ['vip', 'loyal']);
    }

    public function testAddTagsReturnsEarlyForEmptyTagsWithoutQuerying(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');
        $connection->expects(self::never())->method('insertMultiple');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);

        $eventManager = $this->createMock(EventManagerInterface::class);
        $eventManager->expects(self::never())->method('dispatch');

        $manager = new CustomerTagManager($resourceConnection, $eventManager);
        $manager->addTags(42, []);
    }

    public function testRemoveTagDeletes(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('delete')->with(
            'ordo_customer_tag',
            ['customer_id = ?' => 42, 'tag = ?' => 'vip']
        );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $manager = new CustomerTagManager($resourceConnection, $this->createStub(EventManagerInterface::class));
        $manager->removeTag(42, 'vip');
    }

    public function testRemoveTagsDeletesTheWholeListInOneQuery(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('delete')->with(
            'ordo_customer_tag',
            ['customer_id = ?' => 42, 'tag IN (?)' => ['vip', 'loyal']]
        );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $manager = new CustomerTagManager($resourceConnection, $this->createStub(EventManagerInterface::class));
        $manager->removeTags(42, ['vip', 'loyal']);
    }

    public function testRemoveTagsWithEmptyListRunsNoQuery(): void
    {
        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects(self::never())->method('getConnection');

        $manager = new CustomerTagManager($resourceConnection, $this->createStub(EventManagerInterface::class));
        $manager->removeTags(42, []);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHasTagReturnsTrueWhenCountPositive(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchOne')->willReturn(2);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $manager = new CustomerTagManager($resourceConnection, $this->createStub(EventManagerInterface::class));
        self::assertTrue($manager->hasTag(42, 'vip'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetTagsReturnsColumn(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturn(['vip', 'reorder']);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $manager = new CustomerTagManager($resourceConnection, $this->createStub(EventManagerInterface::class));
        self::assertSame(['vip', 'reorder'], $manager->getTags(42));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetCustomerIdsWithTagReturnsIntArray(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturn(['1', '2']);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $manager = new CustomerTagManager($resourceConnection, $this->createStub(EventManagerInterface::class));
        self::assertSame([1, 2], $manager->getCustomerIdsWithTag('vip'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetCustomerIdsWithTagFromSetReturnsOnlyTaggedSubset(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturn(['2']);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $manager = new CustomerTagManager($resourceConnection, $this->createStub(EventManagerInterface::class));
        self::assertSame([2], $manager->getCustomerIdsWithTagFromSet([1, 2, 3], 'inactive'));
    }

    public function testGetCustomerIdsWithTagFromSetReturnsEmptyArrayForEmptyInputWithoutQuerying(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);

        $manager = new CustomerTagManager($resourceConnection, $this->createStub(EventManagerInterface::class));
        self::assertSame([], $manager->getCustomerIdsWithTagFromSet([], 'inactive'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHasAnyTagReturnsTrueWhenCountPositive(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchOne')->willReturn(1);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $manager = new CustomerTagManager($resourceConnection, $this->createStub(EventManagerInterface::class));
        self::assertTrue($manager->hasAnyTag(42, ['vip', 'loyal']));
    }

    public function testHasAnyTagReturnsFalseForEmptyTagsWithoutQuerying(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);

        $manager = new CustomerTagManager($resourceConnection, $this->createStub(EventManagerInterface::class));
        self::assertFalse($manager->hasAnyTag(42, []));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHasAllTagsReturnsTrueWhenEveryTagMatched(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchOne')->willReturn(2);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $manager = new CustomerTagManager($resourceConnection, $this->createStub(EventManagerInterface::class));
        self::assertTrue($manager->hasAllTags(42, ['vip', 'loyal']));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testHasAllTagsReturnsFalseWhenOnlySomeTagsMatched(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchOne')->willReturn(1);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $manager = new CustomerTagManager($resourceConnection, $this->createStub(EventManagerInterface::class));
        self::assertFalse($manager->hasAllTags(42, ['vip', 'loyal']));
    }

    public function testHasAllTagsReturnsFalseForEmptyTagsWithoutQuerying(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);

        $manager = new CustomerTagManager($resourceConnection, $this->createStub(EventManagerInterface::class));
        self::assertFalse($manager->hasAllTags(42, []));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetCustomerIdsWithAnyTagReturnsIntArray(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturn(['1', '2']);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $manager = new CustomerTagManager($resourceConnection, $this->createStub(EventManagerInterface::class));
        self::assertSame([1, 2], $manager->getCustomerIdsWithAnyTag(['vip', 'loyal']));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetCustomerIdsWithAllTagsReturnsIntArray(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturn(['2']);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $manager = new CustomerTagManager($resourceConnection, $this->createStub(EventManagerInterface::class));
        self::assertSame([2], $manager->getCustomerIdsWithAllTags(['vip', 'loyal']));
    }

    public function testGetCustomerIdsWithAnyTagReturnsEmptyArrayForEmptyTagsWithoutQuerying(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);

        $manager = new CustomerTagManager($resourceConnection, $this->createStub(EventManagerInterface::class));
        self::assertSame([], $manager->getCustomerIdsWithAnyTag([]));
    }

    public function testGetCustomerIdsWithAllTagsReturnsEmptyArrayForEmptyTagsWithoutQuerying(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);

        $manager = new CustomerTagManager($resourceConnection, $this->createStub(EventManagerInterface::class));
        self::assertSame([], $manager->getCustomerIdsWithAllTags([]));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSearchTagsReturnsColumn(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturn(['vip', 'vip-gold']);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $manager = new CustomerTagManager($resourceConnection, $this->createStub(EventManagerInterface::class));
        self::assertSame(['vip', 'vip-gold'], $manager->searchTags('vip'));
    }

    public function testSearchTagsReturnsEmptyArrayForEmptyTermWithoutQuerying(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);

        $manager = new CustomerTagManager($resourceConnection, $this->createStub(EventManagerInterface::class));
        self::assertSame([], $manager->searchTags(''));
    }

    /**
     * syncTagForSet() adds the tag to everyone newly qualifying with one multi-row INSERT per
     * 1000 customers, fires one ordo_customer_tags_added per chunk, and removes it from everyone
     * no longer qualifying with one DELETE per 1000 customers.
     */
    public function testSyncTagForSetTagsInChunksAndUntagsNoLongerQualifying(): void
    {
        // 1..2500 qualify; 7 is already tagged. 5000 and 5001 are tagged but no longer qualify.
        $qualifying = range(1, 2500);
        $toTag = array_values(array_diff($qualifying, [7]));

        $inserts = [];
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::exactly(3))->method('insertArray')->willReturnCallback(
            static function (string $table, array $columns, array $rows) use (&$inserts): int {
                self::assertSame('ordo_customer_tag', $table);
                self::assertSame(['customer_id', 'tag', 'added_at'], $columns);
                $inserts[] = $rows;

                return count($rows);
            }
        );
        $connection->expects(self::once())->method('delete')
            ->with('ordo_customer_tag', ['tag = ?' => 'vip', 'customer_id IN (?)' => [5000, 5001]]);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        $events = [];
        $eventManager = $this->createStub(EventManagerInterface::class);
        $eventManager->method('dispatch')->willReturnCallback(
            static function (string $name, array $data) use (&$events): void {
                self::assertSame('ordo_customer_tags_added', $name);
                self::assertSame('vip', $data['tag']);
                $events[] = $data['customer_ids'];
            }
        );

        $manager = $this->getMockBuilder(CustomerTagManager::class)
            ->onlyMethods(['getCustomerIdsWithTagFromSet', 'getCustomerIdsWithTag'])
            ->setConstructorArgs([$resourceConnection, $eventManager])
            ->getMock();
        $manager->expects(self::once())->method('getCustomerIdsWithTagFromSet')
            ->with($qualifying, 'vip')->willReturn([7]);
        $manager->expects(self::once())->method('getCustomerIdsWithTag')->with('vip')->willReturn([7, 5000, 5001]);

        self::assertSame(
            ['tagged' => 2499, 'untagged' => [5000, 5001]],
            $manager->syncTagForSet($qualifying, 'vip')
        );
        self::assertSame([1000, 1000, 499], array_map('count', $inserts));
        self::assertSame($toTag, array_column(array_merge(...$inserts), 0));
        self::assertSame(['vip'], array_values(array_unique(array_column(array_merge(...$inserts), 1))));
        self::assertSame([1000, 1000, 499], array_map('count', $events));
        self::assertSame($toTag, array_merge(...$events));
    }

    /**
     * An overlapping run tagged one of the chunk's customers between the pre-check and the INSERT:
     * the multi-row INSERT is rejected as a whole, and the chunk falls back to addTagIfAbsent()
     * per customer, so the customer the other run tagged is neither counted nor announced again.
     */
    public function testSyncTagForSetFallsBackToOneByOneWhenAnOverlappingRunTaggedSomeoneFirst(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('insertArray')
            ->willThrowException(new DuplicateException('duplicate'));
        $connection->expects(self::never())->method('delete');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        $eventManager = $this->createMock(EventManagerInterface::class);
        $eventManager->expects(self::never())->method('dispatch');

        $manager = $this->getMockBuilder(CustomerTagManager::class)
            ->onlyMethods(['getCustomerIdsWithTagFromSet', 'getCustomerIdsWithTag', 'addTagIfAbsent'])
            ->setConstructorArgs([$resourceConnection, $eventManager])
            ->getMock();
        $manager->method('getCustomerIdsWithTagFromSet')->willReturn([]);
        $manager->method('getCustomerIdsWithTag')->willReturn([5, 6, 8]);
        $claimed = [];
        $manager->expects(self::exactly(3))->method('addTagIfAbsent')->willReturnCallback(
            static function (int $customerId, string $tag) use (&$claimed): bool {
                self::assertSame('vip', $tag);
                $claimed[] = $customerId;

                return $customerId !== 6;
            }
        );

        self::assertSame(['tagged' => 2, 'untagged' => []], $manager->syncTagForSet([5, 6, 8], 'vip'));
        self::assertSame([5, 6, 8], $claimed);
    }

    /**
     * The add-only half, for tags never taken away (loyalty milestones): customers who already
     * carry the tag are left out, the rest are written in one INSERT and announced, nothing is
     * removed.
     */
    public function testAddTagToCustomersAddsOnlyThoseWithoutTheTag(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('insertArray')->willReturnCallback(
            static function (string $table, array $columns, array $rows): int {
                self::assertSame([4, 9], array_column($rows, 0));

                return count($rows);
            }
        );
        $connection->expects(self::never())->method('delete');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);

        $events = [];
        $eventManager = $this->createStub(EventManagerInterface::class);
        $eventManager->method('dispatch')->willReturnCallback(
            static function (string $name, array $data) use (&$events): void {
                $events[] = [$name, $data];
            }
        );

        $manager = $this->getMockBuilder(CustomerTagManager::class)
            ->onlyMethods(['getCustomerIdsWithTagFromSet'])
            ->setConstructorArgs([$resourceConnection, $eventManager])
            ->getMock();
        $manager->expects(self::once())->method('getCustomerIdsWithTagFromSet')
            ->with([2, 4, 9], 'milestone_order_1')->willReturn([2]);

        self::assertSame(2, $manager->addTagToCustomers([2, 4, 9], 'milestone_order_1'));
        self::assertSame(
            [['ordo_customer_tags_added', ['customer_ids' => [4, 9], 'tag' => 'milestone_order_1']]],
            $events
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAddTagToCustomersCanTagWithoutStartingCampaigns(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('insertArray');
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);
        $eventManager = $this->createMock(EventManagerInterface::class);
        $eventManager->expects(self::never())->method('dispatch');
        $manager = $this->getMockBuilder(CustomerTagManager::class)
            ->onlyMethods(['getCustomerIdsWithTagFromSet'])
            ->setConstructorArgs([$resourceConnection, $eventManager])
            ->getMock();
        $manager->method('getCustomerIdsWithTagFromSet')->willReturn([]);

        self::assertSame(2, $manager->addTagToCustomers([4, 9], 'milestone_order_1', false));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSyncTagForSetWritesNothingWhenEveryoneIsAlreadyTaggedAndStillQualifies(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('insertArray');
        $connection->expects(self::never())->method('delete');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);

        $manager = $this->getMockBuilder(CustomerTagManager::class)
            ->onlyMethods(['getCustomerIdsWithTagFromSet', 'getCustomerIdsWithTag'])
            ->setConstructorArgs([$resourceConnection, $this->createStub(EventManagerInterface::class)])
            ->getMock();
        $manager->method('getCustomerIdsWithTagFromSet')->willReturn([5]);
        $manager->method('getCustomerIdsWithTag')->willReturn([5]);

        self::assertSame(['tagged' => 0, 'untagged' => []], $manager->syncTagForSet([5], 'vip'));
    }
}
