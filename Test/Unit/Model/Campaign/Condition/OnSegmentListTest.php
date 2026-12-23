<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign\Condition;

use Ordo\Automation\Model\Campaign\Condition\OnSegmentList;
use Ordo\Automation\Model\Config\Source\SegmentOptions;
use Ordo\Automation\Model\Segment\SegmentMemberStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OnSegmentListTest extends TestCase
{
    public function testAsksForTheStoredListOfTheSegment(): void
    {
        $store = $this->createMock(SegmentMemberStore::class);
        $store->expects(self::exactly(2))->method('isOnList')->willReturnMap([[3, 42, true], [3, 43, false]]);
        $condition = new OnSegmentList($store, $this->createStub(SegmentOptions::class));

        self::assertTrue($condition->isSatisfied(['customer_id' => '42'], ['segment_id' => '3']));
        self::assertFalse($condition->isSatisfied(['customer_id' => 43], ['segment_id' => '3']));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    public static function unusableProvider(): array
    {
        return [
            'no customer' => [[], ['segment_id' => '3']],
            'no segment' => [['customer_id' => 42], []],
            'inside a segment' => [['customer_id' => 42, '_in_segment_visited' => [1]], ['segment_id' => '3']],
        ];
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $params
     */
    #[DataProvider('unusableProvider')]
    public function testMatchesNobodyWithoutACustomerOrSegmentAndInsideASegment(array $context, array $params): void
    {
        $store = $this->createMock(SegmentMemberStore::class);
        $store->expects(self::never())->method('isOnList');
        $condition = new OnSegmentList($store, $this->createStub(SegmentOptions::class));

        self::assertFalse($condition->isSatisfied($context, $params));
        self::assertSame([], $condition->resolveCustomerIds($params));
    }

    public function testOffersTheSegmentsToChooseFrom(): void
    {
        $options = $this->createStub(SegmentOptions::class);
        $options->method('toOptionArray')->willReturn([['value' => 9, 'label' => 'VIP']]);

        self::assertSame([[
            'name' => 'segment_id',
            'label' => 'Segment',
            'options' => [9 => 'VIP'],
            'notice' => 'Checks the list from the last count of the segment, so nothing is calculated again.'
                . ' Changes since that count are not visible yet.',
        ]], (new OnSegmentList($this->createStub(SegmentMemberStore::class), $options))->getParamFields());
    }
}
