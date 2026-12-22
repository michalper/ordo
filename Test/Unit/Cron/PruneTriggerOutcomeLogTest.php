<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Cron\PruneTriggerOutcomeLog;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\RunTimeBudget;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * What this log adds to AbstractPruneOutcomeLog: its tables, key and wording. The batching, locking
 * and rollback are covered in PruneCampaignOutcomeLogTest.
 */
class PruneTriggerOutcomeLogTest extends TestCase
{
    use MakesCronRunLoggerTrait;

    public function testCountsPrunedSendsPerTriggerType(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('from')
            ->with('ordo_trigger_outcome_log', ['entity_id', 'trigger_type'])->willReturnSelf();
        foreach (['where', 'order', 'limit', 'forUpdate'] as $method) {
            $select->method($method)->willReturnSelf();
        }

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('fetchAll')->willReturn([
            ['entity_id' => '1', 'trigger_type' => 'win_back'],
            ['entity_id' => '2', 'trigger_type' => 'offer_expiry'],
            ['entity_id' => '3', 'trigger_type' => 'win_back'],
        ]);
        $connection->expects(self::once())->method('insertOnDuplicate')->with(
            'ordo_trigger_outcome_rollup',
            [['trigger_type' => 'win_back', 'sent' => 2], ['trigger_type' => 'offer_expiry', 'sent' => 1]]
        );
        $connection->expects(self::once())->method('delete')
            ->with('ordo_trigger_outcome_log', ['entity_id IN (?)' => ['1', '2', '3']]);

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnArgument(0);
        $config = $this->createStub(Config::class);
        $config->method('getCampaignOutcomeRetentionDays')->willReturn(365);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: pruned 3 reminder sends with no order older than 365 days.');

        (new PruneTriggerOutcomeLog(
            $resourceConnection,
            $config,
            $this->createStub(RunTimeBudget::class),
            $this->makeCronRunLogger($logger)
        ))->execute();
    }
}
