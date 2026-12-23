<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ResourceModel;

use Magento\Framework\DB\Select;
use Ordo\Automation\Model\ResourceModel\Segment;
use Ordo\Automation\Model\Segment as SegmentModel;
use PHPUnit\Framework\Attributes\DataProvider;

class SegmentTest extends AbstractDbTestCase
{
    public function testInitializesWithSegmentTableAndEntityIdField(): void
    {
        $resource = new Segment($this->makeDbContext());

        self::assertSame('ordo_segment', $resource->getMainTable());
        self::assertSame('entity_id', $resource->getIdFieldName());
    }

    public function testLoadReadsTheSegmentAndItsWebsitesInOneQuery(): void
    {
        [$context, $connection] = $this->makeDbContextWithConnection();
        $websites = $this->createMock(Select::class);
        $websites->expects(self::once())->method('from')
            ->with(['sw' => 'ordo_segment_website'], self::equalTo([new \Zend_Db_Expr('GROUP_CONCAT(sw.website_id)')]))
            ->willReturnSelf();
        $websites->expects(self::once())->method('where')
            ->with('sw.segment_id = ordo_segment.entity_id')->willReturnSelf();
        $websites->method('__toString')->willReturn('SELECT websites');
        $segmentSelect = $this->createMock(Select::class);
        $segmentSelect->method('from')->willReturnSelf();
        $segmentSelect->method('where')->willReturnSelf();
        $segmentSelect->expects(self::once())->method('columns')
            ->with(self::equalTo([SegmentModel::LOADED_WEBSITE_IDS => new \Zend_Db_Expr('(SELECT websites)')]))
            ->willReturnSelf();
        $connection->method('select')->willReturnOnConsecutiveCalls($websites, $segmentSelect);
        $connection->expects(self::once())->method('fetchRow')->with($segmentSelect)
            ->willReturn(['entity_id' => '3', SegmentModel::LOADED_WEBSITE_IDS => '1,2']);
        $segment = $this->createMock(SegmentModel::class);
        $segment->expects(self::once())->method('setData')
            ->with(['entity_id' => '3', SegmentModel::LOADED_WEBSITE_IDS => '1,2']);

        (new Segment($context))->load($segment, 3);
    }

    #[DataProvider('websiteMembership')]
    public function testChecksTheCustomersWebsite(string|false $found, bool $expected): void
    {
        [$context, $connection] = $this->makeDbContextWithConnection();
        $conditions = [];
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnCallback(
            static function (string $condition, mixed $value) use (&$conditions, $select): Select {
                $conditions[$condition] = $value;

                return $select;
            }
        );
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('fetchOne')->with($select)->willReturn($found);

        self::assertSame($expected, (new Segment($context))->isCustomerOnWebsites(42, [1, 2]));
        self::assertSame(['entity_id = ?' => 42, 'website_id IN (?)' => [1, 2]], $conditions);
    }

    /**
     * @return array<string, array{string|false, bool}>
     */
    public static function websiteMembership(): array
    {
        return ['on one of the websites' => ['42', true], 'on another website' => [false, false]];
    }
}
