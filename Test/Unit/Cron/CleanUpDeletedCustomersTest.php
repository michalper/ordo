<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Cron\CleanUpDeletedCustomers;
use Ordo\Automation\Model\Cron\BatchedRowDeleter;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\Gdpr\CustomerDataTableProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CleanUpDeletedCustomersTest extends TestCase
{
    use MakesCronRunLoggerTrait;

    /** @var list<array{string, array<string, int[]>, int, string}> */
    private array $deletes = [];

    /** @var list<int[]> */
    private array $removedNotes = [];

    public function testDeletesTheRowsThenTheNotes(): void
    {
        $this->execute([['7', '9']], false, 'deleted 36 row(s) of customers deleted in Magento, 2 customer(s) done');

        $tables = array_column($this->deletes, 0);
        self::assertCount(36, $tables);
        self::assertContains(['ordo_customer_consent', ['customer_id IN (?)' => [7, 9]], 1234, 'entity_id'], $this->deletes);
        self::assertContains(['ordo_customer_score', ['customer_id IN (?)' => [7, 9]], 1234, 'customer_id'], $this->deletes);
        self::assertSame(
            [
                ['ordo_referral', ['referred_customer_id IN (?)' => [7, 9]], 1234, 'entity_id'],
                ['ordo_referral', ['referrer_customer_id IN (?)' => [7, 9]], 1234, 'entity_id'],
            ],
            array_slice($this->deletes, -2)
        );
        self::assertSame([], array_intersect(CustomerDataTableProvider::RESULT_TABLES, $tables));
        self::assertSame([[7, 9]], $this->removedNotes);
    }

    public function testGoesOnWhileFullRoundsAreFound(): void
    {
        $full = range(1, 500);
        $this->execute(
            [$full, ['501']],
            false,
            'deleted 72 row(s) of customers deleted in Magento, 501 customer(s) done'
        );

        self::assertSame([$full, [501]], $this->removedNotes);
    }

    public function testKeepsTheNotesWhenOutOfTime(): void
    {
        $this->execute([range(1, 500)], true, 'deleted 36 row(s) of customers deleted in Magento, 0 customer(s) done');

        self::assertSame([], $this->removedNotes);
    }

    public function testSaysNothingWhenThereIsNothingToDo(): void
    {
        $this->execute([[]], false, null);

        self::assertSame([], $this->deletes);
        self::assertSame([], $this->removedNotes);
    }

    /**
     * @param list<array<int|string>> $rounds noted ids returned by each read
     */
    private function execute(array $rounds, bool $outOfTime, ?string $summary): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->with('pre_ordo_deleted_customer', ['entity_id'])->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->expects(self::exactly(count($rounds)))->method('limit')->with(500)->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchCol')->willReturnOnConsecutiveCalls(...$rounds);
        $connection->method('delete')->willReturnCallback(function (string $table, array $where): int {
            self::assertSame('pre_ordo_deleted_customer', $table);
            $this->removedNotes[] = $where['entity_id IN (?)'];

            return 1;
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $table): string => 'pre_' . $table);

        $deleter = $this->createStub(BatchedRowDeleter::class);
        $deleter->method('deadline')->willReturn(1234);
        $deleter->method('deleteWhere')->willReturnCallback(
            function (string $table, array $where, int $deadline, string $idColumn = 'entity_id'): int {
                $this->deletes[] = [$table, $where, $deadline, $idColumn];

                return 1;
            }
        );
        $budget = $this->createStub(RunTimeBudget::class);
        $budget->method('isPast')->willReturnMap([[1234, $outOfTime]]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly($summary === null ? 0 : 1))->method('info')
            ->with('Ordo_Automation: ' . $summary . '.');

        (new CleanUpDeletedCustomers(
            $resource,
            new CustomerDataTableProvider(),
            $deleter,
            $budget,
            $this->makeCronRunLogger($logger)
        ))->execute();
    }
}
