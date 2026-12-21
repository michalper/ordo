<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Ordo\Automation\Cron\PruneExhaustedRetries;
use Ordo\Automation\Helper\Config;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PruneExhaustedRetriesTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesBatchedRowDeleterTrait;

    public function testDeletesOnlyExhaustedRowsPastTheRetentionFromEachRetryTable(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getExhaustedRetryRetentionDays')->willReturn(90);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            'Ordo_Automation: pruned failed sends that ran out of retries more than 90 days ago'
            . ' (ordo_campaign_action_retry 1, ordo_message_send_retry 2, ordo_push_send_retry 3).'
        );

        (new PruneExhaustedRetries($config, $this->makeBatchedRowDeleter([1, 2, 3]), $this->makeCronRunLogger($logger)))
            ->execute();

        self::assertSame(
            ['ordo_campaign_action_retry', 'ordo_message_send_retry', 'ordo_push_send_retry'],
            array_column($this->deleteCalls, 0)
        );
        foreach ($this->deleteCalls as [, $where, $deadline]) {
            self::assertSame(['next_retry_at < ?', 'attempts >= ?'], array_keys($where));
            self::assertDateNear(strtotime('-90 days'), $where['next_retry_at < ?']);
            self::assertSame(5, $where['attempts >= ?']);
            self::assertSame(1234, $deadline);
        }
    }
}
