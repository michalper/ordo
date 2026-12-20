<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Ordo\Automation\Model\Cron\BatchedRowDeleter;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Prune cron tests mock Model\Cron\BatchedRowDeleter (its own batching is covered by
 * Test\Unit\Model\Cron\BatchedRowDeleterTest) and record every deleteWhere() call, so a test can
 * assert the exact table, WHERE and deadline each prune bucket passes.
 */
trait MakesBatchedRowDeleterTrait
{
    /** @var list<array{0: string, 1: array<int|string, mixed>, 2: int}> */
    private array $deleteCalls = [];

    /**
     * @param list<int> $returns rows "deleted" by each consecutive deleteWhere() call
     */
    private function makeBatchedRowDeleter(array $returns, int $deadline = 1234): BatchedRowDeleter&MockObject
    {
        $deleter = $this->createMock(BatchedRowDeleter::class);
        $deleter->expects(self::once())->method('deadline')->willReturn($deadline);
        $deleter->expects(self::exactly(count($returns)))->method('deleteWhere')
            ->willReturnCallback(function (string $table, array $where, int $deadlineArg) use (&$returns): int {
                $this->deleteCalls[] = [$table, $where, $deadlineArg];

                return (int) array_shift($returns);
            });

        return $deleter;
    }

    private static function assertDateNear(int $expectedTimestamp, mixed $actual): void
    {
        self::assertIsString($actual);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $actual);
        self::assertEqualsWithDelta($expectedTimestamp, strtotime($actual), 5);
    }
}
