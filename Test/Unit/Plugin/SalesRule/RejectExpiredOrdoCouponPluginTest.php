<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Plugin\SalesRule;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\Utility;
use Ordo\Automation\Model\Coupon\OrdoCouponExpiry;
use Ordo\Automation\Plugin\SalesRule\RejectExpiredOrdoCouponPlugin;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class RejectExpiredOrdoCouponPluginTest extends TestCase
{
    private OrdoCouponExpiry&MockObject $expiry;

    protected function setUp(): void
    {
        $this->expiry = $this->createMock(OrdoCouponExpiry::class);
        $this->expiry->method('isExpired')->willReturnCallback(fn (string $code) => $code === 'OLD');
    }

    public function testAnExpiredOrdoCouponNoLongerApplies(): void
    {
        $rule = $this->rule(Rule::COUPON_TYPE_SPECIFIC);
        $address = $this->address('OLD');
        $rule->expects(self::once())->method('setIsValidForAddress')->with($address, false);

        self::assertFalse($this->plugin()->afterCanProcessRule($this->createStub(Utility::class), true, $rule, $address));
    }

    public function testAValidCouponStillApplies(): void
    {
        $rule = $this->rule(Rule::COUPON_TYPE_SPECIFIC);
        $rule->expects(self::never())->method('setIsValidForAddress');

        self::assertTrue($this->plugin()->afterCanProcessRule($this->createStub(Utility::class), true, $rule, $this->address('NEW')));
    }

    /**
     * @return array<string, array{bool, int, ?string}>
     */
    public static function untouchedProvider(): array
    {
        return [
            'rule already refused' => [false, Rule::COUPON_TYPE_SPECIFIC, 'OLD'],
            'rule without a coupon' => [true, Rule::COUPON_TYPE_NO_COUPON, 'OLD'],
            'no code in the cart' => [true, Rule::COUPON_TYPE_SPECIFIC, null],
            'empty code' => [true, Rule::COUPON_TYPE_SPECIFIC, ''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('untouchedProvider')]
    public function testOtherwiseMagentosAnswerStands(bool $result, int $couponType, ?string $code): void
    {
        $rule = $this->rule($couponType);
        $rule->expects(self::never())->method('setIsValidForAddress');

        self::assertSame(
            $result,
            $this->plugin()->afterCanProcessRule($this->createStub(Utility::class), $result, $rule, $this->address($code))
        );
    }

    private function plugin(): RejectExpiredOrdoCouponPlugin
    {
        return new RejectExpiredOrdoCouponPlugin($this->expiry);
    }

    private function rule(int $couponType): Rule&MockObject
    {
        // getCouponType() is a magic data getter: set the data on a real (constructor-less) rule.
        $rule = $this->getMockBuilder(Rule::class)->disableOriginalConstructor()
            ->onlyMethods(['setIsValidForAddress'])->getMock();
        $rule->setData('coupon_type', (string) $couponType);

        return $rule;
    }

    private function address(?string $couponCode): Address
    {
        $quote = (new \ReflectionClass(Quote::class))->newInstanceWithoutConstructor();
        $quote->setData('coupon_code', $couponCode);
        $address = $this->getMockBuilder(Address::class)->disableOriginalConstructor()->onlyMethods(['getQuote'])->getMock();
        $address->method('getQuote')->willReturn($quote);

        return $address;
    }
}
