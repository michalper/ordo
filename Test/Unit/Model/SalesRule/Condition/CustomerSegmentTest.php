<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\SalesRule\Condition;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Item;
use Magento\Rule\Model\Condition\Context;
use Ordo\Automation\Model\Config\Source\SegmentOptions;
use Ordo\Automation\Model\SalesRule\Condition\CustomerSegment;
use Ordo\Automation\Model\Segment\SegmentMatcher;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class CustomerSegmentTest extends TestCase
{
    private SegmentMatcher&MockObject $segmentMatcher;

    protected function setUp(): void
    {
        $this->segmentMatcher = $this->createMock(SegmentMatcher::class);
        $this->segmentMatcher->method('isSegmentEnabled')->willReturnCallback(fn (int $id) => $id !== 99);
    }

    /**
     * @return array<string, array{string, ?int, bool, bool}>
     */
    public static function membershipProvider(): array
    {
        return [
            'member, "is"' => ['==', 7, true, true],
            'non-member, "is"' => ['==', 7, false, false],
            'member, "is not"' => ['!=', 7, true, false],
            'non-member, "is not"' => ['!=', 7, false, true],
            'guest, "is"' => ['==', null, false, false],
            'guest, "is not"' => ['!=', null, false, true],
        ];
    }

    /**
     * Magento validates cart rules against the cart's address, which holds its cart behind
     * getQuote() rather than in its data.
     */
    #[DataProvider('membershipProvider')]
    public function testTheCartsCustomerIsCheckedAgainstTheChosenSegment(
        string $operator,
        ?int $customerId,
        bool $inSegment,
        bool $expected
    ): void {
        $this->segmentMatcher->method('isCustomerInSegment')->willReturnCallback(
            fn (int $segmentId, int $id) => $segmentId === 28 && $id === $customerId && $inSegment
        );
        if ($customerId === null) {
            $this->segmentMatcher->expects(self::never())->method('isCustomerInSegment');
        }

        $condition = $this->condition($operator, '28');

        self::assertSame($expected, $condition->validate($this->address($customerId)));
    }

    public function testACartItemIsCheckedThroughItsCart(): void
    {
        $this->segmentMatcher->method('isCustomerInSegment')->with(28, 7)->willReturn(true);
        $item = $this->getMockBuilder(Item::class)->disableOriginalConstructor()->onlyMethods(['getQuote'])->getMock();
        $item->method('getQuote')->willReturn($this->quote(7));

        self::assertTrue($this->condition('==', '28')->validate($item));
        self::assertTrue($this->condition('==', '28')->validate($this->quote(7)));
    }

    public function testAModelWithoutACartNeverMatchesASegment(): void
    {
        $this->segmentMatcher->expects(self::never())->method('isCustomerInSegment');
        $model = $this->getMockBuilder(\Magento\Framework\Model\AbstractModel::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();

        self::assertFalse($this->condition('==', '28')->validate($model));
    }

    /**
     * A switched-off segment has no members, but "is not in" it must not give everyone the
     * discount: neither operator matches.
     */
    public function testADisabledSegmentMatchesNobodyEitherWay(): void
    {
        $this->segmentMatcher->method('isCustomerInSegment')->willReturn(false);

        self::assertFalse($this->condition('==', '99')->validate($this->address(7)));
        self::assertFalse($this->condition('!=', '99')->validate($this->address(7)));
        self::assertFalse($this->condition('!=', '99')->validate($this->address(null)));
    }

    public function testTheEnabledCheckRunsOncePerSegment(): void
    {
        $matcher = $this->createMock(SegmentMatcher::class);
        $matcher->expects(self::once())->method('isSegmentEnabled')->with(28)->willReturn(true);
        $condition = new CustomerSegment($this->context(), $matcher, $this->createStub(SegmentOptions::class));
        $condition->setData(['operator' => '!=', 'value' => '28']);

        self::assertTrue($condition->validate($this->address(null)));
        self::assertTrue($condition->validate($this->address(null)));
    }

    public function testNoSegmentChosenNeverMatches(): void
    {
        $this->segmentMatcher->expects(self::never())->method('isCustomerInSegment');

        self::assertFalse($this->condition('==', '')->validate($this->address(7)));
        self::assertFalse($this->condition('!=', '')->validate($this->address(7)));
    }

    /**
     * Totals are collected several times per request: the segment is evaluated once.
     */
    public function testMembershipIsEvaluatedOncePerSegmentAndCustomer(): void
    {
        $this->segmentMatcher->expects(self::exactly(2))->method('isCustomerInSegment')->willReturn(true);
        $condition = $this->condition('==', '28');

        $condition->validate($this->address(7));
        $condition->validate($this->address(7));
        $condition->validate($this->address(8));
    }

    public function testThePickerOffersIsAndIsNotAndEverySegment(): void
    {
        $segmentOptions = $this->createStub(SegmentOptions::class);
        $segmentOptions->method('toOptionArray')->willReturn([['value' => 28, 'label' => 'VIP']]);
        $condition = new CustomerSegment($this->context(), $this->segmentMatcher, $segmentOptions);
        $condition->loadAttributeOptions();

        self::assertSame(
            [CustomerSegment::ATTRIBUTE => 'Customer is in Ordo segment'],
            array_map('strval', (array) $condition->getData('attribute_option'))
        );
        self::assertSame(
            [['==', 'is'], ['!=', 'is not']],
            array_map(fn (array $o) => [$o['value'], (string) $o['label']], $condition->getOperatorSelectOptions())
        );
        self::assertSame('select', $condition->getInputType());
        self::assertSame('select', $condition->getValueElementType());
        self::assertSame([['value' => 28, 'label' => 'VIP']], $condition->getValueSelectOptions());
    }

    private function condition(string $operator, string $segmentId): CustomerSegment
    {
        $condition = new CustomerSegment($this->context(), $this->segmentMatcher, $this->createStub(SegmentOptions::class));
        $condition->setData(['operator' => $operator, 'value' => $segmentId]);

        return $condition;
    }

    private function context(): Context
    {
        return $this->createStub(Context::class);
    }

    private function address(?int $customerId): Address
    {
        $address = $this->getMockBuilder(Address::class)->disableOriginalConstructor()->onlyMethods(['getQuote'])->getMock();
        $address->method('getQuote')->willReturn($this->quote($customerId));

        return $address;
    }

    private function quote(?int $customerId): Quote
    {
        $quote = (new \ReflectionClass(Quote::class))->newInstanceWithoutConstructor();
        $quote->setData('customer_id', $customerId);

        return $quote;
    }
}
