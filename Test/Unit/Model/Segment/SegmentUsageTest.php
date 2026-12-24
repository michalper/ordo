<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Segment;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\Segment\SegmentUsage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SegmentUsageTest extends TestCase
{
    /** @var array<string, array<int, mixed>> rows by the table they are read from */
    private array $rows = [];

    /** @var array<string, array<int, array<int, mixed>>> where() arguments by table */
    private array $filters = [];

    public function testAnUnusedSegmentHasNoUsage(): void
    {
        self::assertSame([], $this->usage()->describe(5));
    }

    public function testListsEveryPlaceOnce(): void
    {
        $this->rows = [
            'ordo_campaign_trigger' => [$this->row(1, 'Joined', '{"segment_id":"5"}')],
            'ordo_campaign_condition' => [
                $this->row('1', 'Joined', '{"segment_id":5}'),
                $this->row(2, 'Nested', '{"logic":"any","conditions":[{"type":"tag","params":{"tag":"5"}},'
                    . '{"type":"in_segment","params":{"segment_id":"5"}}]}'),
                $this->row(3, 'Other', '{"segment_id":"55"}'),
            ],
            'ordo_campaign_action' => [$this->row(4, 'Action', '{"segment_id":"5"}')],
            'ordo_segment_condition' => [
                $this->row(8, 'Bigger', '{"segment_id":"5"}'),
                $this->row(9, 'Unrelated', '{"segment_id":"6"}'),
            ],
            'ordo_ad_audience' => ['Ads'],
            'salesrule' => [
                $this->row(3, 'VIP -10%', '{"attribute":null,"conditions":[{"attribute":"sku","value":"5"},'
                    . '{"conditions":[{"attribute":"ordo_segment","value":"5"}]}]}'),
                $this->row(4, 'Other rule', '{"conditions":[{"attribute":"ordo_segment","value":"6"},'
                    . '{"attribute":"base_subtotal","value":"5"}]}'),
            ],
        ];

        self::assertSame([
            'campaign "Joined"',
            'campaign "Nested"',
            'campaign "Action"',
            'segment "Bigger"',
            'ad audience "Ads"',
            'cart price rule "VIP -10%"',
        ], $this->usage()->describe(5));
        self::assertSame([['part.params LIKE ?', '%"segment_id"%']], $this->filters['ordo_campaign_action']);
        self::assertSame(
            [['part.params LIKE ?', '%"segment_id"%'], ['owner.entity_id != ?', 5]],
            $this->filters['ordo_segment_condition']
        );
        self::assertSame([['segment_id = ?', 5]], $this->filters['ordo_ad_audience']);
        self::assertSame(
            [['conditions_serialized LIKE ?', '%"ordo_segment"%']],
            $this->filters['salesrule']
        );
    }

    #[DataProvider('unreadableParams')]
    public function testParamsWithoutTheSegmentAreIgnored(string $params): void
    {
        $this->rows = [
            'ordo_campaign_condition' => [$this->row(1, 'A', $params)],
            'salesrule' => [$this->row(1, 'B', $params)],
        ];

        self::assertSame([], $this->usage()->describe(5));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unreadableParams(): array
    {
        return [
            'broken JSON' => ['{"segment_id":"5"'],
            'not a list' => ['"5"'],
            'text instead of an id' => ['{"segment_id":"5x","attribute":"ordo_segment","value":"5x"}'],
            'no value' => ['{"segment_id":null,"attribute":"ordo_segment"}'],
            'children that are not conditions' => ['{"conditions":["5"]}'],
        ];
    }

    /**
     * @return array{id: int|string, name: string, params: string}
     */
    private function row(int|string $id, string $name, string $params): array
    {
        return ['id' => $id, 'name' => $name, 'params' => $params];
    }

    private function usage(): SegmentUsage
    {
        $tables = new \SplObjectStorage();
        $read = fn (Select $select): array => $this->rows[$tables[$select]] ?? [];
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturnCallback(function () use ($tables): Select {
            $select = $this->createStub(Select::class);
            $select->method('from')->willReturnCallback(
                static function (array|string $table) use ($select, $tables): Select {
                    $tables[$select] = is_array($table) ? $table['part'] : $table;

                    return $select;
                }
            );
            $select->method('where')->willReturnCallback(
                function (string $condition, mixed $value) use ($select, $tables): Select {
                    $this->filters[$tables[$select]][] = [$condition, $value];

                    return $select;
                }
            );
            $select->method('join')->willReturnSelf();
            $select->method('order')->willReturnSelf();

            return $select;
        });
        $connection->method('fetchAll')->willReturnCallback($read);
        $connection->method('fetchCol')->willReturnCallback($read);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return new SegmentUsage($resource);
    }
}
