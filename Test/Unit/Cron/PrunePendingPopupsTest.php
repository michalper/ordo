<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Cron\PrunePendingPopups;
use Ordo\Automation\Helper\Config;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PrunePendingPopupsTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesBatchedRowDeleterTrait;

    public function testExecuteDeletesDeliveredAndExpiredRowsInBatchesAndLogs(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: pruned 3 delivered and 2 expired-undelivered pending popups.');

        $this->makeCron([3, 2], 99, [1 => 0, 2 => 24], $logger)->execute();

        self::assertCount(2, $this->deleteCalls);

        [$table, $where, $deadline] = $this->deleteCalls[0];
        self::assertSame('ordo_pending_popup', $table);
        self::assertSame([0, 'delivered_at < ?'], array_keys($where));
        self::assertSame('delivered_at IS NOT NULL', $where[0]);
        self::assertDateNear(strtotime('-24 hours'), $where['delivered_at < ?']);
        self::assertSame(99, $deadline);

        [$table, $where, $deadline] = $this->deleteCalls[1];
        self::assertSame('ordo_pending_popup', $table);
        self::assertSame([0, 1, 'expires_at < ?'], array_keys($where));
        self::assertSame('delivered_at IS NULL', $where[0]);
        self::assertSame('expires_at IS NOT NULL', $where[1]);
        self::assertDateNear(time(), $where['expires_at < ?']);
        self::assertSame(99, $deadline);
    }

    public function testShownPopupsAreKeptAsLongAsTheLongestCapNeedsThem(): void
    {
        $this->makeCron([0, 0], 99, [1 => 24, 2 => 168, 3 => 48], $this->createStub(LoggerInterface::class))->execute();

        self::assertDateNear(strtotime('-168 hours'), $this->deleteCalls[0][1]['delivered_at < ?']);
    }

    public function testAPopupNobodySawIsDiscardedAfterTheLimit(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: pruned 0 delivered and 7 expired-undelivered pending popups.');

        $this->makeCron([0, 2, 5], 99, [1 => 0], $logger, 30)->execute();

        [$table, $where, $deadline] = $this->deleteCalls[2];
        self::assertSame('ordo_pending_popup', $table);
        self::assertSame([0, 'created_at < ?'], array_keys($where));
        self::assertSame('delivered_at IS NULL', $where[0]);
        self::assertDateNear(strtotime('-30 days'), $where['created_at < ?']);
        self::assertSame(99, $deadline);
    }

    /**
     * @param int[] $deleted
     * @param array<int, int> $capHours store id => popup frequency cap
     */
    private function makeCron(
        array $deleted,
        int $deadline,
        array $capHours,
        LoggerInterface $logger,
        int $maxAgeDays = 0
    ): PrunePendingPopups {
        $config = $this->createStub(Config::class);
        $config->method('getPopupFrequencyCapHours')->willReturnCallback(
            static fn (int $storeId): int => $capHours[$storeId]
        );
        $config->method('getPopupMaxAgeDays')->willReturn($maxAgeDays);
        $stores = [];
        foreach (array_keys($capHours) as $storeId) {
            $store = $this->createStub(StoreInterface::class);
            $store->method('getId')->willReturn((string) $storeId);
            $stores[] = $store;
        }
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn($stores);

        return new PrunePendingPopups(
            $this->makeBatchedRowDeleter($deleted, $deadline),
            $this->makeCronRunLogger($logger),
            $config,
            $storeManager
        );
    }
}
