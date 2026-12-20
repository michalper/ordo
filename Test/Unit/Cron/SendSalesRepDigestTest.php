<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Statement\Pdo\Mysql as Statement;
use Ordo\Automation\Cron\SendSalesRepDigest;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SendSalesRepDigestTest extends TestCase
{
    use MakesCronRunLoggerTrait;

    /** @var list<array{string, mixed[]}> calls made on the select, in order */
    private array $selectCalls = [];

    /** @var array<string, array<string, mixed>> rep email => template vars */
    private array $sent = [];

    /** @var list<string> */
    private array $infoLog = [];

    /** @var list<string> */
    private array $errorLog = [];

    /**
     * @param list<array<string, string|null>> $rows what the digest query returns
     */
    private function makeCron(array $rows, bool $enabled = true, ?string $failingRep = null): SendSalesRepDigest
    {
        $config = $this->createStub(Config::class);
        $config->method('isSalesRepDigestEnabled')->willReturn($enabled);

        $select = $this->createStub(Select::class);
        foreach (['from', 'join', 'where', 'order'] as $method) {
            $select->method($method)->willReturnCallback(function (...$args) use ($method, &$select) {
                while ($args !== [] && end($args) === null) {
                    array_pop($args); // defaulted optional arguments
                }
                $this->selectCalls[] = [$method, $args];
                return $select;
            });
        }

        $statement = $this->createStub(Statement::class);
        $statement->method('fetch')->willReturnOnConsecutiveCalls(...[...$rows, false]);

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('query')->willReturnCallback(
            static fn (Select $query): Statement => $query === $select ? $statement : throw new \LogicException()
        );

        $resourceConnection = $this->createMock(ResourceConnection::class);
        $resourceConnection->expects($enabled ? self::atLeastOnce() : self::never())
            ->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(static fn (string $t): string => 'pfx_' . $t);

        $emailSender = $this->createStub(ReminderEmailSender::class);
        $emailSender->method('send')->willReturnCallback(
            function (string $template, array $vars, string $to) use ($failingRep): void {
                self::assertSame('ordo_sales_rep_digest', $template);
                if ($to === $failingRep) {
                    throw new \RuntimeException('SMTP down');
                }
                $this->sent[$to] = $vars;
            }
        );

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(function (string $message): void {
            $this->infoLog[] = $message;
        });
        $logger->method('error')->willReturnCallback(function (string $message): void {
            $this->errorLog[] = $message;
        });

        return new SendSalesRepDigest($config, $resourceConnection, $emailSender, $this->makeCronRunLogger($logger));
    }

    /**
     * @return array<string, string|null>
     */
    private function row(int $customerId, string $tag, string $rep, ?string $first = 'Jan', ?string $last = 'Kowalski'): array
    {
        return [
            'customer_id' => (string) $customerId,
            'tag' => $tag,
            'firstname' => $first,
            'lastname' => $last,
            'rep_email' => $rep,
        ];
    }

    public function testDoesNothingWhenTheDigestIsDisabled(): void
    {
        $this->makeCron([$this->row(5, 'inactive', 'rep@example.com')], false)->execute();

        self::assertSame([], $this->sent);
        self::assertSame([], $this->infoLog);
    }

    public function testReadsNameAndRepEmailOfTaggedCustomersInOneQuery(): void
    {
        $this->makeCron([])->execute();

        self::assertSame([
            ['from', [['t' => 'pfx_ordo_customer_tag'], ['customer_id', 'tag']]],
            ['join', [['c' => 'pfx_customer_entity'], 'c.entity_id = t.customer_id', ['firstname', 'lastname']]],
            ['join', [['rep' => 'pfx_customer_entity_varchar'], 'rep.entity_id = c.entity_id', ['rep_email' => 'rep.value']]],
            ['join', [['rep_attribute' => 'pfx_eav_attribute'], 'rep_attribute.attribute_id = rep.attribute_id', []]],
            ['join', [
                ['entity_type' => 'pfx_eav_entity_type'],
                'entity_type.entity_type_id = rep_attribute.entity_type_id',
                [],
            ]],
            ['where', ['t.tag IN (?)', ['inactive', 'reorder_cycle_at_risk', 'churn_risk']]],
            ['where', ['rep_attribute.attribute_code = ?', 'ordo_sales_rep_email']],
            ['where', ['entity_type.entity_type_code = ?', 'customer']],
            ['where', ["rep.value <> ''"]],
            ['order', ['t.entity_id']],
        ], $this->selectCalls);
        self::assertSame([], $this->sent);
        self::assertSame(['Ordo_Automation: sent 0 sales rep digests.'], $this->infoLog);
    }

    public function testSendsEachRepOneDigestWithTheirCustomersPerSignal(): void
    {
        $this->makeCron([
            $this->row(5, 'inactive', 'anna@example.com'),
            $this->row(6, 'inactive', 'piotr@example.com', 'Ewa', null),
            $this->row(7, 'churn_risk', 'anna@example.com', 'Ola', 'Nowak'),
            $this->row(8, 'reorder_cycle_at_risk', 'anna@example.com', null, 'Lis'),
            $this->row(9, 'inactive', 'anna@example.com', 'Adam', 'Mazur'),
        ])->execute();

        self::assertSame([
            'anna@example.com' => [
                'customer_count' => 2,
                'customer_names' => [['name' => 'Jan Kowalski (#5)'], ['name' => 'Adam Mazur (#9)']],
                'has_inactive' => true,
                'at_risk_count' => 1,
                'at_risk_customer_names' => [['name' => 'Lis (#8)']],
                'has_at_risk' => true,
                'churn_risk_count' => 1,
                'churn_risk_customer_names' => [['name' => 'Ola Nowak (#7)']],
                'has_churn_risk' => true,
                'total_count' => 4,
            ],
            'piotr@example.com' => [
                'customer_count' => 1,
                'customer_names' => [['name' => 'Ewa (#6)']],
                'has_inactive' => true,
                'at_risk_count' => 0,
                'at_risk_customer_names' => [],
                'has_at_risk' => false,
                'churn_risk_count' => 0,
                'churn_risk_customer_names' => [],
                'has_churn_risk' => false,
                'total_count' => 1,
            ],
        ], $this->sent);
        self::assertSame(['Ordo_Automation: sent 2 sales rep digests.'], $this->infoLog);
    }

    public function testSendsADigestForARepWithOnlyAtRiskOrChurnRiskCustomers(): void
    {
        $this->makeCron([
            $this->row(7, 'reorder_cycle_at_risk', 'anna@example.com'),
            $this->row(8, 'churn_risk', 'piotr@example.com'),
        ])->execute();

        self::assertSame(['anna@example.com', 'piotr@example.com'], array_keys($this->sent));
        self::assertFalse($this->sent['anna@example.com']['has_inactive']);
        self::assertTrue($this->sent['anna@example.com']['has_at_risk']);
        self::assertTrue($this->sent['piotr@example.com']['has_churn_risk']);
        self::assertSame(1, $this->sent['piotr@example.com']['total_count']);
    }

    public function testAFailedSendIsLoggedAndTheOtherRepsStillGetTheirs(): void
    {
        $this->makeCron([
            $this->row(5, 'inactive', 'anna@example.com'),
            $this->row(6, 'inactive', 'piotr@example.com'),
        ], true, 'anna@example.com')->execute();

        self::assertSame(['piotr@example.com'], array_keys($this->sent));
        self::assertCount(1, $this->errorLog);
        self::assertStringContainsString('send sales rep digest to anna@example.com', $this->errorLog[0]);
        self::assertSame(['Ordo_Automation: sent 1 sales rep digests.'], $this->infoLog);
    }
}
