<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Plugin\Customer;

use Magento\Customer\Model\ResourceModel\Grid\Collection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Plugin\Customer\SegmentGridFilterPlugin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SegmentGridFilterPluginTest extends TestCase
{
    public function testOtherFiltersGoToMagento(): void
    {
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::never())->method('getSelect');
        $calls = [];

        $result = (new SegmentGridFilterPlugin())->aroundAddFieldToFilter(
            $collection,
            function (mixed ...$arguments) use (&$calls): void {
                $calls[] = $arguments;
            },
            'email',
            ['like' => '%a%']
        );

        self::assertSame($collection, $result);
        self::assertSame([['email', ['like' => '%a%']]], $calls);
    }

    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    public static function conditionProvider(): array
    {
        return [
            'from the grid' => [['eq' => '7'], 7],
            'plain value' => ['7', 7],
            'another comparison' => [['like' => '%7%'], 0],
            'not a number' => [['eq' => 'x'], 0],
        ];
    }

    #[DataProvider('conditionProvider')]
    public function testTheSegmentFilterReadsTheStoredMembers(mixed $condition, int $segmentId): void
    {
        $members = $this->createMock(Select::class);
        $members->expects(self::once())->method('from')
            ->with('pfx_ordo_segment_member', ['customer_id'])->willReturnSelf();
        $members->expects(self::once())->method('where')->with('segment_id = ?', $segmentId)->willReturnSelf();
        $members->method('assemble')->willReturn('SELECT members');
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($members);

        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('where')->with('main_table.entity_id IN (SELECT members)');
        $collection = $this->createStub(Collection::class);
        $collection->method('getConnection')->willReturn($connection);
        $collection->method('getSelect')->willReturn($select);
        $collection->method('getTable')->willReturnCallback(static fn (string $table): string => 'pfx_' . $table);

        self::assertSame($collection, (new SegmentGridFilterPlugin())->aroundAddFieldToFilter(
            $collection,
            fn () => self::fail('Magento has no such column'),
            'ordo_segment_id',
            $condition
        ));
    }
}
