<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Segment;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Ordo\Automation\Model\Campaign\ConditionPool;
use Ordo\Automation\Model\Segment\ConditionRowsNormalizer;
use Ordo\Automation\Model\Segment\SegmentCountPreview;
use Ordo\Automation\Model\Segment\SegmentMemberResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SegmentCountPreviewTest extends TestCase
{
    /** @var array<int, array{0: string, 1: array<string, mixed>}> */
    private array $written = [];

    /** @var array<int, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}> */
    private array $updates = [];

    /** @var array<int, array{0: string, 1: string}> */
    private array $messages = [];

    /** @var array<int, mixed> */
    private array $read = [];

    /** @var array<int, mixed> */
    private array $resolved = [];

    private mixed $row = false;

    private ?\Throwable $failure = null;

    public function testARequestStoresWhatTheFormHoldsAndQueuesIt(): void
    {
        $token = $this->makePreview()->request(4, 9, [
            'condition_logic' => 'any',
            'website_ids' => ['1', '', 'x', '3'],
            'conditions' => [
                ['type' => 'tag', 'params_json' => '{"tags":["vip"]}'],
                'garbage',
                ['type' => ''],
            ],
        ]);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $token);
        self::assertSame([['pfx_ordo_segment_count_preview', [
            'user_id' => 4,
            'token' => $token,
            'definition' => '{"segment_id":9,"logic":"any","website_ids":[1,3],'
                . '"conditions":[{"type":"tag","params":"{\"tags\":[\"vip\"]}"}]}',
            'status' => 'queued',
            'size' => null,
            'requested_at' => '2026-01-01 12:00:00',
        ]]], $this->written);
        self::assertSame([['ordo.automation.segment.audience_size', 'preview:4:' . $token]], $this->messages);
    }

    public function testAnEmptyFormIsCountedToo(): void
    {
        $first = $this->makePreview()->request(4, 0, []);
        $second = $this->makePreview()->request(4, 0, ['condition_logic' => 'nonsense']);

        self::assertNotSame($first, $second);
        foreach ($this->written as [, $row]) {
            self::assertSame(
                '{"segment_id":0,"logic":"all","website_ids":[],"conditions":[]}',
                $row['definition']
            );
        }
    }

    /**
     * @return array<string, array{0: mixed, 1: array{status: string, size: int|null}|null}>
     */
    public static function statusProvider(): array
    {
        return [
            'replaced' => [false, null],
            'waiting' => [['status' => 'queued', 'size' => null], ['status' => 'queued', 'size' => null]],
            'counted' => [['status' => 'done', 'size' => '12'], ['status' => 'done', 'size' => 12]],
            'unreadable' => [['status' => null, 'size' => null], ['status' => 'failed', 'size' => null]],
        ];
    }

    /**
     * @param array{status: string, size: int|null}|null $expected
     */
    #[DataProvider('statusProvider')]
    public function testStatus(mixed $row, ?array $expected): void
    {
        $this->row = $row;

        self::assertSame($expected, $this->makePreview()->getStatus(4, 'abc'));
        self::assertSame([
            ['pfx_ordo_segment_count_preview', ['status', 'size', 'definition']],
            ['user_id = ?', 4],
            ['token = ?', 'abc'],
        ], $this->read);
    }

    public function testCountStoresTheNumberOfCustomers(): void
    {
        $this->row = ['status' => 'queued', 'definition' => json_encode([
            'segment_id' => 9,
            'logic' => 'any',
            'website_ids' => [3],
            'conditions' => [
                ['type' => 'tag', 'params' => '{"tags":["vip"]}'],
                ['type' => 'custom', 'params' => '{}'],
            ],
        ])];

        $this->makePreview()->count('preview:4:abc');

        self::assertSame([
            [['type' => 'tag', 'params' => ['tags' => ['vip']]], ['type' => 'custom', 'params' => []]],
            'any',
            [3],
            9,
        ], $this->resolved);
        $where = ['user_id = ?' => 4, 'token = ?' => 'abc'];
        self::assertSame([
            ['pfx_ordo_segment_count_preview', ['status' => 'running'], $where],
            ['pfx_ordo_segment_count_preview', ['status' => 'done', 'size' => 2], $where],
        ], $this->updates);
    }

    /**
     * @return array<string, array{0: string, 1: mixed}>
     */
    public static function nothingToCountProvider(): array
    {
        return [
            'replaced by a newer request' => ['preview:4:abc', false],
            'delivered again' => ['preview:4:abc', ['status' => 'done', 'definition' => '{}']],
            'no token' => ['preview:4', false],
        ];
    }

    #[DataProvider('nothingToCountProvider')]
    public function testNothingToCount(string $message, mixed $row): void
    {
        $this->row = $row;

        $this->makePreview()->count($message);

        self::assertSame([], $this->updates);
        self::assertSame([], $this->resolved);
    }

    public function testAFailedCountIsMarkedAndReported(): void
    {
        $this->row = ['status' => 'running', 'definition' => json_encode([
            'segment_id' => 0, 'logic' => 'all', 'website_ids' => [], 'conditions' => [],
        ])];
        $this->failure = new \RuntimeException('db gone');

        try {
            $this->makePreview()->count('preview:4:abc');
            self::fail('The consumer logs it');
        } catch (\RuntimeException $e) {
            self::assertSame('db gone', $e->getMessage());
        }

        self::assertSame(['running', 'failed'], array_map(static fn (array $u): mixed => $u[1]['status'], $this->updates));
    }

    public function testAnUnreadableDefinitionFails(): void
    {
        $this->row = ['status' => 'queued', 'definition' => null];

        $this->expectException(\JsonException::class);
        $this->makePreview()->count('preview:4:abc');
    }

    private function makePreview(): SegmentCountPreview
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnCallback(function (string $table, array $columns) use ($select): Select {
            $this->read[] = [$table, $columns];
            return $select;
        });
        $select->method('where')->willReturnCallback(function (string $sql, mixed $value) use ($select): Select {
            $this->read[] = [$sql, $value];
            return $select;
        });
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchRow')->willReturnCallback(fn (): mixed => $this->row);
        $connection->method('insertOnDuplicate')->willReturnCallback(function (string $table, array $data): int {
            $this->written[] = [$table, $data];
            return 1;
        });
        $connection->method('update')->willReturnCallback(function (string $table, array $data, array $where): int {
            $this->updates[] = [$table, $data, $where];
            return 1;
        });
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $table): string => 'pfx_' . $table);

        $publisher = $this->createStub(PublisherInterface::class);
        $publisher->method('publish')->willReturnCallback(function (string $topic, string $message): void {
            $this->messages[] = [$topic, $message];
        });
        $resolver = $this->createStub(SegmentMemberResolver::class);
        $resolver->method('resolveUnsaved')->willReturnCallback(function (mixed ...$arguments): array {
            if ($this->failure !== null) {
                throw $this->failure;
            }
            $this->resolved = $arguments;
            return [5, 6];
        });
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtDate')->willReturn('2026-01-01 12:00:00');

        return new SegmentCountPreview(
            $resource,
            $publisher,
            new ConditionRowsNormalizer($this->createStub(ConditionPool::class)),
            $resolver,
            $dateTime
        );
    }
}
