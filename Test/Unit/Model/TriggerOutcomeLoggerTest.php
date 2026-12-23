<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\TriggerOutcomeLogger;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class TriggerOutcomeLoggerTest extends TestCase
{
    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('distinct')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('group')->willReturnSelf();

        return $select;
    }

    public function testLogSentInsertsRow(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('insert')->with(
            'ordo_trigger_outcome_log',
            self::callback(function (array $data): bool {
                return $data['trigger_type'] === TriggerOutcomeLogger::TRIGGER_WIN_BACK
                    && $data['customer_id'] === 42
                    && isset($data['sent_at']);
            })
        );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new TriggerOutcomeLogger($resourceConnection);
        $logger->logSent(TriggerOutcomeLogger::TRIGGER_WIN_BACK, 42);
    }

    public function testMarkActedUpdatesMostRecentUnactedRow(): void
    {
        $placedAt = $this->createMock(Select::class);
        $placedAt->expects(self::once())->method('from')->with('sales_order', ['created_at'])->willReturnSelf();
        $placedAt->expects(self::once())->method('where')->with('entity_id = ?', 99)->willReturnSelf();
        $placedAt->method('__toString')->willReturn('PLACED_AT');
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($placedAt);
        $connection->expects(self::once())->method('update')->with(
            'ordo_trigger_outcome_log',
            self::callback(fn (array $data): bool => $data['order_id'] === 99 && isset($data['acted_at'])),
            self::callback(function (array $where): bool {
                return $where['customer_id = ?'] === 42
                    && in_array('acted_at IS NULL', $where, true)
                    && array_key_exists('sent_at >= ?', $where)
                    && in_array('sent_at <= (PLACED_AT)', $where, true);
            })
        );

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new TriggerOutcomeLogger($resourceConnection);
        $logger->markActed(42, 99);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetStatsComputesResponseRateAndFillsMissingTriggers(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchAll')->willReturnOnConsecutiveCalls(
            [['trigger_type' => TriggerOutcomeLogger::TRIGGER_WIN_BACK, 'sent' => '4']],
            [['trigger_type' => TriggerOutcomeLogger::TRIGGER_WIN_BACK, 'orders' => '1', 'revenue' => '149.990000']]
        );

        // Win-back has live and pruned sends, offer expiry only pruned ones.
        $connection->expects(self::once())->method('fetchPairs')->willReturn([
            TriggerOutcomeLogger::TRIGGER_WIN_BACK => '6',
            TriggerOutcomeLogger::TRIGGER_OFFER_EXPIRY => '3',
        ]);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $logger = new TriggerOutcomeLogger($resourceConnection);
        $stats = $logger->getStats();

        self::assertSame(
            ['sent' => 10, 'responded' => 1, 'response_rate' => 10.0, 'recovered_revenue' => 149.99],
            $stats[TriggerOutcomeLogger::TRIGGER_WIN_BACK]
        );
        self::assertSame(
            ['sent' => 0, 'responded' => 0, 'response_rate' => 0.0, 'recovered_revenue' => 0.0],
            $stats[TriggerOutcomeLogger::TRIGGER_REORDER_REMINDER]
        );
        self::assertSame(
            ['sent' => 3, 'responded' => 0, 'response_rate' => 0.0, 'recovered_revenue' => 0.0],
            $stats[TriggerOutcomeLogger::TRIGGER_OFFER_EXPIRY]
        );
        self::assertCount(5, $stats);
    }
}
