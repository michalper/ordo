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
     * syncTagForSet()'s own real logic (the pre-check skip, the claim-before-count tag, the
     * recovered-customer untag) is only ever exercised through its 4 constituent public methods
     * - each already covered by its own dedicated test above - so this stubs those 4 instead of
     * mocking raw SQL, and asserts only the orchestration syncTagForSet() itself adds: who gets
     * addTagIfAbsent()'d, who gets removeTag()'d, and the {tagged, untagged} it reports back.
     */
    public function testSyncTagForSetTagsNewlyQualifyingAndUntagsNoLongerQualifying(): void
    {
        $manager = $this->getMockBuilder(CustomerTagManager::class)
            ->onlyMethods(['getCustomerIdsWithTagFromSet', 'addTagIfAbsent', 'getCustomerIdsWithTag', 'removeTag'])
            ->setConstructorArgs([
                $this->createStub(ResourceConnection::class),
                $this->createStub(EventManagerInterface::class),
            ])
            ->getMock();

        // Customers 5 and 7 qualify; 7 is already tagged, so only 5 should be newly tagged.
        $manager->expects(self::once())->method('getCustomerIdsWithTagFromSet')
            ->with([5, 7], 'vip')->willReturn([7]);
        $manager->expects(self::once())->method('addTagIfAbsent')->with(5, 'vip')->willReturn(true);
        // Customer 9 is currently tagged but no longer qualifies - must be untagged.
        $manager->expects(self::once())->method('getCustomerIdsWithTag')->with('vip')->willReturn([7, 9]);
        $manager->expects(self::once())->method('removeTag')->with(9, 'vip');

        self::assertSame(['tagged' => 1, 'untagged' => [9]], $manager->syncTagForSet([5, 7], 'vip'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSyncTagForSetSkipsAddingWhenAlreadyTaggedAndSkipsRemovingWhenStillQualifying(): void
    {
        $manager = $this->getMockBuilder(CustomerTagManager::class)
            ->onlyMethods(['getCustomerIdsWithTagFromSet', 'addTagIfAbsent', 'getCustomerIdsWithTag', 'removeTag'])
            ->setConstructorArgs([
                $this->createStub(ResourceConnection::class),
                $this->createStub(EventManagerInterface::class),
            ])
            ->getMock();

        $manager->method('getCustomerIdsWithTagFromSet')->willReturn([5]);
        $manager->expects(self::never())->method('addTagIfAbsent');
        $manager->method('getCustomerIdsWithTag')->willReturn([5]);
        $manager->expects(self::never())->method('removeTag');

        self::assertSame(['tagged' => 0, 'untagged' => []], $manager->syncTagForSet([5], 'vip'));
    }
}
