<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Coupon;

use Magento\Framework\App\ResourceConnection;

/**
 * Whether a coupon code is one Ordo minted with a "valid for N days" limit that has passed.
 * Coupons Ordo didn't date (and every coupon Magento itself generates) are never "expired" here:
 * their validity stays exactly what the cart price rule says.
 */
class OrdoCouponExpiry
{
    /**
     * The expiry per code (null = Ordo didn't date it), not the yes/no answer: a long-running
     * process such as a queue consumer keeps this object, and "not expired" must still turn into
     * "expired" once the time passes.
     *
     * @var array<string, ?int>
     */
    private array $expiresAtByCode = [];

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function isExpired(string $couponCode): bool
    {
        if (!array_key_exists($couponCode, $this->expiresAtByCode)) {
            // Totals are collected several times per request; one lookup per code is enough.
            $this->expiresAtByCode[$couponCode] = $this->lookup($couponCode);
        }
        $expiresAt = $this->expiresAtByCode[$couponCode];

        return $expiresAt !== null && $expiresAt <= time();
    }

    private function lookup(string $couponCode): ?int
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from(['e' => $this->resourceConnection->getTableName('ordo_coupon_expiry')], ['expires_at'])
            ->joinInner(
                ['c' => $this->resourceConnection->getTableName('salesrule_coupon')],
                'c.coupon_id = e.coupon_id',
                []
            )
            ->where('c.code = ?', $couponCode)
            ->limit(1);
        $expiresAt = (string) $connection->fetchOne($select);

        // Stored in UTC (CouponGenerator writes gmdate()).
        return $expiresAt === '' ? null : (int) strtotime($expiresAt . ' UTC');
    }
}
