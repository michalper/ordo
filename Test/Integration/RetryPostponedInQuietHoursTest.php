<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Api\Campaign\ActionInterface;
use Ordo\Automation\Cron\RetryFailedMessageSends;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Campaign\ActionPool;
use Ordo\Automation\Model\Campaign\CustomerTimezoneResolver;
use Ordo\Automation\Model\Campaign\QuietHoursGate;
use PHPUnit\Framework\TestCase;

/**
 * A failed send retried in quiet hours, with the real retry table, quiet hours gate and dispatcher:
 * the retry itself waits. It used to schedule a campaign resume, which ran the later steps of the
 * campaign a second time. Rolled back; the send is a stub.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/RetryPostponedInQuietHoursTest.php
 */
class RetryPostponedInQuietHoursTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ResourceConnection $resource;
    private AdapterInterface $connection;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    }

    protected function setUp(): void
    {
        $this->resource = self::$objectManager->get(ResourceConnection::class);
        $this->connection = $this->resource->getConnection();
        $this->connection->beginTransaction();
        // Only this test's row is due.
        $this->connection->delete($this->resource->getTableName('ordo_message_send_retry'));
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testTheRetryWaitsForTheEndOfQuietHoursAndIsThenSentOnce(): void
    {
        $campaignId = $this->insert('ordo_campaign', ['name' => 'Retry in quiet hours']);
        $actionId = $this->insert('ordo_campaign_action', ['campaign_id' => $campaignId, 'type' => 'send_email']);
        $context = ['customer_id' => 1, 'campaign_id' => $campaignId, 'ordo_action_id' => $actionId];
        $this->insert('ordo_message_send_retry', [
            'action_type' => 'send_email',
            'context' => json_encode($context),
            'params' => '{}',
            'attempts' => 1,
            'next_retry_at' => '2020-01-01 00:00:00',
        ]);

        $sends = 0;
        $this->runRetryCron(true, $sends);

        $retry = $this->retryRow();
        self::assertSame(0, $sends);
        self::assertSame('1', (string) $retry['attempts'], 'waiting uses up no attempt');
        self::assertGreaterThan(gmdate('Y-m-d H:i:s'), $retry['next_retry_at']);
        self::assertStringEndsWith(':00:00', $retry['next_retry_at']);
        self::assertSame($context, json_decode($retry['context'], true));
        self::assertSame('0', (string) $this->connection->fetchOne(
            $this->connection->select()
                ->from($this->resource->getTableName('ordo_campaign_scheduled_action'), ['COUNT(*)'])
                ->where('campaign_id = ?', $campaignId)
        ), 'no campaign resume');

        $this->connection->update(
            $this->resource->getTableName('ordo_message_send_retry'),
            ['next_retry_at' => '2020-01-01 00:00:00']
        );
        $this->runRetryCron(false, $sends);

        self::assertSame(1, $sends);
        self::assertFalse($this->retryRow());
    }

    private function runRetryCron(bool $quietHours, int &$sends): void
    {
        $hour = (int) gmdate('G');
        $config = $this->createStub(Config::class);
        $config->method('isQuietHoursEnabled')->willReturn($quietHours);
        $config->method('getQuietHoursStartHour')->willReturn($hour);
        $config->method('getQuietHoursEndHour')->willReturn(($hour + 2) % 24);
        $timezoneResolver = $this->createStub(CustomerTimezoneResolver::class);
        $timezoneResolver->method('resolve')->willReturn(new \DateTimeZone('UTC'));
        $gate = self::$objectManager->create(QuietHoursGate::class, [
            'config' => $config,
            'customerTimezoneResolver' => $timezoneResolver,
        ]);

        $action = $this->createStub(ActionInterface::class);
        $action->method('execute')->willReturnCallback(
            static function (array &$context) use ($gate, &$sends): void {
                if ($gate->allows(1, $context['campaign_id'], $context['ordo_action_id'], $context, 1)) {
                    $sends++;
                }
            }
        );
        $actionPool = $this->createStub(ActionPool::class);
        $actionPool->method('get')->willReturn($action);

        self::$objectManager->create(RetryFailedMessageSends::class, ['actionPool' => $actionPool])->execute();
    }

    /**
     * @return array<string, string>|false
     */
    private function retryRow(): array|false
    {
        return $this->connection->fetchRow(
            $this->connection->select()->from($this->resource->getTableName('ordo_message_send_retry'))
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insert(string $table, array $row): int
    {
        $this->connection->insert($this->resource->getTableName($table), $row);

        return (int) $this->connection->lastInsertId();
    }
}
