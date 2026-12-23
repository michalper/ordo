<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\BackgroundJob;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\BackgroundJob\NewsletterConsentJob;
use PHPUnit\Framework\TestCase;

class NewsletterConsentJobTest extends TestCase
{
    /** @var array<int, array<int, mixed>> */
    private array $conditions = [];

    /** @var array<int, array<int, mixed>> */
    private array $joins = [];

    /** @var array<int, array<int, mixed>> */
    private array $inserts = [];

    /**
     * @param array<int, array<int, string>> $batches
     * @param int[] $added rows really added, per batch
     */
    private function job(array $batches, array $added): NewsletterConsentJob
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::exactly(count($batches)))->method('from')
            ->with(['s' => 'pre_newsletter_subscriber'], ['subscriber_id', 'customer_id'])->willReturnSelf();
        $select->method('joinLeft')->willReturnCallback(function (mixed ...$args) use ($select): Select {
            $this->joins[] = array_slice($args, 0, 3);
            return $select;
        });
        $select->method('where')->willReturnCallback(function (mixed ...$args) use ($select): Select {
            $this->conditions[] = array_filter($args, static fn (mixed $arg): bool => $arg !== null);
            return $select;
        });
        $select->expects(self::exactly(count($batches)))->method('order')->with('s.subscriber_id')->willReturnSelf();
        $select->expects(self::exactly(count($batches)))->method('limit')->with(1000)->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('quoteInto')->willReturnCallback(
            static fn (string $text, string $value): string => str_replace('?', "'$value'", $text)
        );
        $connection->expects(self::exactly(count($batches)))->method('fetchPairs')->with($select)
            ->willReturnOnConsecutiveCalls(...$batches);
        $connection->method('insertOnDuplicate')->willReturnCallback(function (mixed ...$args) use (&$added): int {
            $this->inserts[] = $args;
            return (int) array_shift($added);
        });
        $connection->method('insertMultiple')->willReturnCallback(function (mixed ...$args): int {
            $this->inserts[] = $args;
            return 999;
        });

        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $name): string => 'pre_' . $name);

        return new NewsletterConsentJob($resource);
    }

    public function testAllowsEachSubscriberOnceAndLogsIt(): void
    {
        $result = $this->job([[5 => '70', 8 => '71', 9 => '70']], [2])->run();

        self::assertSame('Allowed promotional emails for 2 more customer(s).', $result);
        $same = ['channel' => 'email', 'topic' => 'promotional', 'consented' => 1, 'source' => 'newsletter_existing'];
        $rows = [['customer_id' => 70] + $same, ['customer_id' => 71] + $same];
        self::assertSame([
            ['pre_ordo_customer_consent_topic', $rows, ['customer_id']],
            ['pre_ordo_customer_consent_log', $rows],
        ], $this->inserts);
    }

    public function testReadsOnlySubscribersWithoutAChoiceOrAnEmailOptOut(): void
    {
        self::assertSame('Allowed promotional emails for 0 more customer(s).', $this->job([[]], [])->run());

        self::assertSame([], $this->inserts);
        self::assertSame([
            [
                ['t' => 'pre_ordo_customer_consent_topic'],
                "t.customer_id = s.customer_id AND t.channel = 'email' AND t.topic = 'promotional'",
                [],
            ],
            [
                ['c' => 'pre_ordo_customer_consent'],
                "c.customer_id = s.customer_id AND c.consented = 0 AND c.channel = 'email'",
                [],
            ],
        ], $this->joins);
        self::assertSame([
            ['s.subscriber_id > ?', 0],
            ['s.subscriber_status = ?', 1],
            ['s.customer_id > 0'],
            ['t.entity_id IS NULL'],
            ['c.entity_id IS NULL'],
        ], $this->conditions);
    }

    public function testContinuesAfterAFullBatchFromTheLastSubscriber(): void
    {
        $full = [];
        for ($id = 1; $id <= 1000; $id++) {
            $full[$id + 10] = (string) $id;
        }

        $result = $this->job([$full, [2000 => '5000']], [1000, 1])->run();

        self::assertSame('Allowed promotional emails for 1001 more customer(s).', $result);
        self::assertSame(['s.subscriber_id > ?', 1010], $this->conditions[5]);
        self::assertCount(4, $this->inserts);
    }
}
