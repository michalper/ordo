<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;

/**
 * Reminds a customer of an unused Ordo coupon before its "valid for N days" runs out: dispatches
 * TRIGGER_COUPON_EXPIRING once per coupon, `Config::getCouponExpiryReminderDaysBefore()` days
 * ahead. The merchant writes the actual message as a campaign on that trigger, same as the
 * loyalty points expiry reminder (ADR 0090).
 *
 * Only coupons that have not been used, are not yet expired, and were minted for a customer.
 * Claimed by setting `ordo_coupon_expiry.reminded_at` with a conditional UPDATE before
 * dispatching, so two overlapping runs can't both remind; a failed dispatch releases the claim
 * for the next run.
 *
 * @phpstan-type CouponExpiringRow array{
 *     coupon_id: int|string,
 *     customer_id: int|string,
 *     expires_at: string,
 *     code: string
 * }
 */
class SendCouponExpiringReminders
{
    private const string TABLE = 'ordo_coupon_expiry';

    public function __construct(
        private readonly Config $config,
        private readonly ResourceConnection $resourceConnection,
        private readonly CampaignDispatcher $campaignDispatcher,
        private readonly CronRunLogger $cronRunLogger,
        private readonly TimezoneInterface $timezone,
        private readonly CampaignDispatchPublisher $publisher
    ) {
    }

    public function execute(): void
    {
        $daysBefore = $this->config->getCouponExpiryReminderDaysBefore();
        if ($daysBefore <= 0) {
            return;
        }

        // With no campaign listening, a claim would only use up the reminder (docs/adr/0135).
        if (!$this->campaignDispatcher->hasCampaignsForTrigger(CampaignTriggerInterface::TRIGGER_COUPON_EXPIRING)) {
            return;
        }

        $now = time();
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::TABLE);

        $select = $connection->select()
            ->from(['e' => $table], ['e.coupon_id', 'e.customer_id', 'e.expires_at'])
            ->joinInner(
                ['c' => $this->resourceConnection->getTableName('salesrule_coupon')],
                'c.coupon_id = e.coupon_id',
                ['c.code']
            )
            ->where('e.reminded_at IS NULL')
            ->where('e.customer_id IS NOT NULL')
            ->where('e.expires_at > ?', gmdate('Y-m-d H:i:s', $now))
            ->where('e.expires_at <= ?', gmdate('Y-m-d H:i:s', $now + $daysBefore * 86400))
            ->where('c.times_used = 0')
            // A coupon valid no longer than the reminder period would be "expiring soon" from the
            // moment the customer gets it. Its reminder waits until half of its time has passed.
            ->where(sprintf(
                'c.created_at IS NULL OR c.created_at < e.expires_at - INTERVAL %d DAY'
                . ' OR TIMESTAMPDIFF(SECOND, c.created_at, ?) >= TIMESTAMPDIFF(SECOND, ?, e.expires_at)',
                $daysBefore
            ), gmdate('Y-m-d H:i:s', $now));

        /** @var array<int, CouponExpiringRow> $rows */
        $rows = $connection->fetchAll($select);

        $queued = 0;
        foreach (array_chunk($rows, CampaignDispatchPublisher::BATCH_SIZE) as $chunk) {
            $queued += $this->claimAndPublish($chunk, $now);
        }

        $this->cronRunLogger->logSummary(sprintf('queued %d coupon expiring triggers', $queued));
    }

    /**
     * Claims before publishing, so a coupon is never reminded about twice; when publishing fails
     * the claims are given back and the next run tries again.
     *
     * @param CouponExpiringRow[] $rows
     * @return int how many coupons were queued
     */
    private function claimAndPublish(array $rows, int $now): int
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::TABLE);

        $contexts = [];
        foreach ($rows as $row) {
            $couponId = (int) $row['coupon_id'];
            $claimed = $connection->update(
                $table,
                ['reminded_at' => gmdate('Y-m-d H:i:s', $now)],
                ['coupon_id = ?' => $couponId, 'reminded_at IS NULL']
            ) === 1;
            if (!$claimed) {
                continue;
            }

            $contexts[$couponId] = [
                'customer_id' => (int) $row['customer_id'],
                'coupon_code' => $row['code'],
                'coupon_expires_at' => $this->timezone->formatDate(
                    $this->timezone->date(new \DateTime($row['expires_at'], new \DateTimeZone('UTC'))),
                    \IntlDateFormatter::MEDIUM
                ),
            ];
        }

        if ($contexts === []) {
            return 0;
        }

        try {
            $this->publisher->publishMany(
                CampaignTriggerInterface::TRIGGER_COUPON_EXPIRING,
                array_values($contexts)
            );
        } catch (\Throwable $e) {
            $connection->update($table, ['reminded_at' => null], ['coupon_id IN (?)' => array_keys($contexts)]);
            $this->cronRunLogger->logFailure(sprintf('queue %d coupon expiring triggers', count($contexts)), $e);

            return 0;
        }

        return count($contexts);
    }
}
