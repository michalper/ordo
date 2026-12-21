<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\FlagManager;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Cron\RefreshCoPurchaseIndex;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use Ordo\Automation\Model\Recommendation\CoPurchaseIndex;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class RefreshCoPurchaseIndexTest extends TestCase
{
    private const string NOW = '2026-12-21 10:00:00';

    private CoPurchaseIndex&MockObject $index;

    private FlagManager&MockObject $flagManager;

    private CronRunLogger&MockObject $logger;

    /** @var string[] */
    private array $refreshed = [];

    /** how many SKUs the cron pulled from skusAfter() */
    private int $pulled = 0;

    /** @var string|null the cursor skusAfter() was started from */
    private ?string $startedAfter = null;

    protected function setUp(): void
    {
        $this->refreshed = [];
        $this->pulled = 0;
        $this->startedAfter = null;
        $this->index = $this->createMock(CoPurchaseIndex::class);
        $this->index->method('refreshSku')->willReturnCallback(function (string $sku): int {
            $this->refreshed[] = $sku;

            return 1;
        });
        $this->flagManager = $this->createMock(FlagManager::class);
        $this->logger = $this->createMock(CronRunLogger::class);
    }

    public function testAFreshCycleRebuildsEverySkuThenRemovesWhatItDidNotReach(): void
    {
        $this->stubSkus(['A', 'B', 'C']);
        $this->flagManager->method('getFlagData')->willReturn(null);
        $this->flagManager->expects(self::never())->method('saveFlag');
        $this->flagManager->expects(self::once())->method('deleteFlag')->with(RefreshCoPurchaseIndex::FLAG_CODE);
        $this->index->expects(self::once())->method('deleteRefreshedBefore')->with(self::NOW)->willReturn(5);
        $this->logger->expects(self::once())->method('logSummary')
            ->with('refreshed 3 product(s), rebuild cycle finished, removed 5 outdated row(s)');

        $this->makeCron(false)->execute();

        self::assertSame('', $this->startedAfter);
        self::assertSame(['A', 'B', 'C'], $this->refreshed);
    }

    public function testARunOutOfTimeSavesWhereItStoppedAndKeepsTheRows(): void
    {
        $this->stubSkus(['A', 'B', 'C', 'D']);
        $this->flagManager->method('getFlagData')->willReturn(null);
        $this->flagManager->expects(self::once())->method('saveFlag')
            ->with(RefreshCoPurchaseIndex::FLAG_CODE, ['cursor' => 'B', 'cycle_started_at' => self::NOW]);
        $this->flagManager->expects(self::never())->method('deleteFlag');
        $this->index->expects(self::never())->method('deleteRefreshedBefore');
        $this->logger->expects(self::once())->method('logSummary')->with('refreshed 2 product(s), continuing next run');

        $this->makeCron(true, 2)->execute();

        self::assertSame(['A', 'B'], $this->refreshed);
        // It stops reading SKUs right there instead of running through the rest of the store.
        self::assertSame(3, $this->pulled);
    }

    public function testARunOutOfTimeBeforeTheFirstSkuNeverFinishesTheCycle(): void
    {
        $this->stubSkus(['A']);
        $this->flagManager->method('getFlagData')
            ->willReturn(['cursor' => 'M', 'cycle_started_at' => '2026-12-21 07:00:00']);
        $this->flagManager->expects(self::once())->method('saveFlag')
            ->with(RefreshCoPurchaseIndex::FLAG_CODE, ['cursor' => 'M', 'cycle_started_at' => '2026-12-21 07:00:00']);
        $this->index->expects(self::never())->method('deleteRefreshedBefore');

        $this->makeCron(true, 0)->execute();

        self::assertSame([], $this->refreshed);
    }

    public function testANextRunCarriesOnFromTheSavedCursorAndCycleStart(): void
    {
        $this->stubSkus(['N', 'O']);
        $this->flagManager->method('getFlagData')
            ->willReturn(['cursor' => 'M', 'cycle_started_at' => '2026-12-21 07:00:00']);
        $this->index->expects(self::once())->method('deleteRefreshedBefore')->with('2026-12-21 07:00:00')->willReturn(0);

        $this->makeCron(false)->execute();

        self::assertSame('M', $this->startedAfter);
        self::assertSame(['N', 'O'], $this->refreshed);
    }

    public function testAMalformedFlagStartsAFreshCycle(): void
    {
        $this->stubSkus([]);
        $this->flagManager->method('getFlagData')->willReturn(['cursor' => 12, 'cycle_started_at' => false]);
        $this->index->expects(self::once())->method('deleteRefreshedBefore')->with(self::NOW)->willReturn(0);

        $this->makeCron(false)->execute();

        self::assertSame('', $this->startedAfter);
    }

    public function testAFailingSkuSavesTheProgressBeforeItAndRethrows(): void
    {
        $this->index = $this->createMock(CoPurchaseIndex::class);
        $this->index->method('skusAfter')->willReturnCallback(static function (): \Generator {
            yield 'A';
            yield 'B';
        });
        $this->index->method('refreshSku')->willReturnCallback(
            static fn (string $sku): int => $sku === 'B' ? throw new \RuntimeException('gone away') : 1
        );
        $this->flagManager->method('getFlagData')->willReturn(null);
        $this->flagManager->expects(self::once())->method('saveFlag')
            ->with(RefreshCoPurchaseIndex::FLAG_CODE, ['cursor' => 'A', 'cycle_started_at' => self::NOW]);
        $this->index->expects(self::never())->method('deleteRefreshedBefore');

        $this->expectExceptionMessage('gone away');
        $this->makeCron(false)->execute();
    }

    /**
     * @param string[] $skus
     */
    private function stubSkus(array $skus): void
    {
        $this->index->method('skusAfter')->willReturnCallback(function (string $after) use ($skus): \Generator {
            $this->startedAfter = $after;
            foreach ($skus as $sku) {
                $this->pulled++;
                yield $sku;
            }
        });
    }

    /**
     * @param int $skusInTime how many SKUs fit in the budget when $runsOut
     */
    private function makeCron(bool $runsOut, int $skusInTime = PHP_INT_MAX): RefreshCoPurchaseIndex
    {
        $budget = $this->createStub(RunTimeBudget::class);
        $budget->method('deadline')->willReturn(1000);
        $budget->method('isPast')->willReturnCallback(
            fn (): bool => $runsOut && count($this->refreshed) >= $skusInTime
        );
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtDate')->willReturn(self::NOW);

        return new RefreshCoPurchaseIndex($this->index, $this->flagManager, $budget, $dateTime, $this->logger);
    }
}
