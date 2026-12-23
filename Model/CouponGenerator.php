<?php
declare(strict_types=1);

namespace Ordo\Automation\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Math\Random;
use Magento\SalesRule\Api\Data\CouponInterface;
use Magento\SalesRule\Model\CouponFactory;
use Magento\SalesRule\Model\ResourceModel\Coupon as CouponResource;
use Magento\SalesRule\Model\Rule;
use Psr\Log\LoggerInterface;

/**
 * Generates a single-use coupon code tied to an existing SalesRule (the admin creates the
 * discount rule once — e.g. "10% off", coupon type "Specific Coupon" — and this just mints
 * a fresh code against it per customer/event, instead of every customer sharing one code).
 */
class CouponGenerator
{
    public function __construct(
        private readonly CouponFactory $couponFactory,
        private readonly CouponResource $couponResource,
        private readonly Random $random,
        private readonly ResourceConnection $resourceConnection,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * $campaignId, when given (Model\Campaign\Action\GenerateCoupon passes its own context's
     * campaign_id), is logged to ordo_coupon_campaign_log so Model\ResourceModel\RevenueAnalytics\
     * Grid\Collection can later show which campaign generated a coupon that was actually used -
     * see docs/adr/0028. Logging failure is swallowed (logged, not thrown): losing the
     * attribution row must never cost the merchant the coupon code itself, which by this point
     * has already been minted and saved.
     */
    /**
     * $validDays, when given, makes the coupon stop working that many days from now (see
     * recordExpiry()); $customerId is who it was minted for, so the expiry reminder knows whom
     * to remind.
     */
    public function generate(
        int $ruleId,
        string $prefix = 'ORDO',
        int $usageLimit = 1,
        ?int $campaignId = null,
        ?int $validDays = null,
        ?int $customerId = null
    ): string {
        $code = $prefix . '-' . strtoupper($this->random->getRandomString(10));

        $coupon = $this->couponFactory->create();
        $coupon->setRuleId($ruleId);
        $coupon->setCode($code);
        $coupon->setType($this->couponTypeFor($ruleId));
        $coupon->setUsageLimit($usageLimit);
        $coupon->setUsagePerCustomer(1);
        // Deliberately NOT calling setIsPrimary() at all — leave the column NULL. The admin's
        // own "Manage Coupon Codes" grid (Magento\SalesRule\Model\ResourceModel\Coupon\
        // Collection::addGeneratedCouponsFilter()) filters is_primary with an explicit
        // ['null' => 1] condition, not "is_primary = 0" — a coupon saved with is_primary=false
        // (which persists as 0, not NULL) is silently excluded from that query. Confirmed via a
        // real CI run: the coupon generates successfully every time (logged, code returned) but
        // never appeared in the grid even after a full 60s poll, with salesrule_coupon
        // unreachable post-hoc since the test's own cleanup deletes the rule (cascades its
        // coupons) before any diagnostic dump could run — this filter mismatch is the actual
        // root cause, not a display/timing race.

        $expiresAt = $validDays !== null && $validDays > 0 ? gmdate('Y-m-d H:i:s', time() + $validDays * 86400) : null;
        if ($expiresAt !== null) {
            // Shown in the rule's "Manage Coupon Codes" grid. Magento itself never checks it -
            // Plugin\SalesRule\RejectExpiredOrdoCoupon does, from ordo_coupon_expiry below.
            $coupon->setExpirationDate($expiresAt);
        }

        $this->couponResource->save($coupon);
        $couponId = (int) $coupon->getId();

        if ($expiresAt !== null) {
            $this->recordExpiry($couponId, $expiresAt, $customerId);
        }

        if ($campaignId !== null) {
            $this->logCampaignAttribution($couponId, $campaignId);
        }

        return $code;
    }

    /**
     * salesrule_coupon.type is its own enum, not Rule::COUPON_TYPE_*. Magento's rule lookup
     * (Magento\SalesRule\Model\ResourceModel\Rule\Collection::getCouponCodeSelect()) accepts a
     * code only when this type matches the rule: "manual" for a "Specific Coupon" rule without
     * "Use Auto Generation", "generated" for every other rule. Only generated codes are listed in
     * the rule's "Manage Coupon Codes" grid.
     */
    private function couponTypeFor(int $ruleId): int
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->resourceConnection->getTableName('salesrule'), ['rule_id'])
            ->where('rule_id = ?', $ruleId)
            ->where('coupon_type = ?', Rule::COUPON_TYPE_SPECIFIC)
            ->where('use_auto_generation = ?', 0);

        return $connection->fetchOne($select)
            ? CouponInterface::TYPE_MANUAL
            : CouponInterface::TYPE_GENERATED;
    }

    /**
     * Not swallowed like the attribution row: a coupon promised as "valid for 7 days" that then
     * never expires would be a wrong promise, so a failure here fails the action (ADR 0068).
     */
    private function recordExpiry(int $couponId, string $expiresAt, ?int $customerId): void
    {
        $this->resourceConnection->getConnection()->insert(
            $this->resourceConnection->getTableName('ordo_coupon_expiry'),
            [
                'coupon_id' => $couponId,
                'customer_id' => $customerId !== null && $customerId > 0 ? $customerId : null,
                'expires_at' => $expiresAt,
            ]
        );
    }

    private function logCampaignAttribution(int $couponId, int $campaignId): void
    {
        try {
            $connection = $this->resourceConnection->getConnection();
            $connection->insert($this->resourceConnection->getTableName('ordo_coupon_campaign_log'), [
                'coupon_id' => $couponId,
                'campaign_id' => $campaignId,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                'Ordo_Automation: failed to log coupon #%d as generated by campaign #%d: %s',
                $couponId,
                $campaignId,
                $e->getMessage()
            ));
        }
    }
}
