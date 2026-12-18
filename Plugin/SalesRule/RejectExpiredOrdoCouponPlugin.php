<?php
declare(strict_types=1);

namespace Ordo\Automation\Plugin\SalesRule;

use Magento\Quote\Model\Quote\Address;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\Utility;
use Ordo\Automation\Model\Coupon\OrdoCouponExpiry;

/**
 * Magento stores a coupon's own expiration date but never checks it - a coupon works as long as
 * its cart price rule does. This makes a coupon Ordo minted with "valid for N days" stop
 * applying once that time is up. A rule that no longer applies also makes Magento refuse the
 * code in the cart ("The coupon code isn't valid"), so there's nothing else to hook.
 */
class RejectExpiredOrdoCouponPlugin
{
    public function __construct(
        private readonly OrdoCouponExpiry $ordoCouponExpiry
    ) {
    }

    public function afterCanProcessRule(Utility $subject, bool $result, Rule $rule, Address $address): bool
    {
        $couponType = $rule->getCouponType();
        if (!$result || (is_numeric($couponType) && (int) $couponType === Rule::COUPON_TYPE_NO_COUPON)) {
            return $result;
        }

        $couponCode = $address->getQuote()->getCouponCode();
        if (!is_string($couponCode) || $couponCode === '' || !$this->ordoCouponExpiry->isExpired($couponCode)) {
            return $result;
        }

        $rule->setIsValidForAddress($address, false);

        return false;
    }
}
