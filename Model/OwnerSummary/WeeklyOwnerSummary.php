<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\OwnerSummary;

use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Model\CampaignOutcomeLogger;
use Ordo\Automation\Model\Health\CronQueueHealth;

/**
 * The numbers behind the store owner's weekly summary email (Cron\SendWeeklyOwnerSummary).
 *
 * Everything comes from data Ordo already keeps: sends, orders and revenue from
 * CampaignOutcomeLogger::getStatsForWindow() (same first-plausible-match attribution as the
 * campaign reports, holdout rows excluded), alerts from what Cron\DetectAnomalies already
 * recorded in the window, plus queued campaign work that is stuck right now.
 */
class WeeklyOwnerSummary
{
    /**
     * A campaign needs at least this many sends in the week before it can be named the weakest -
     * below that, one lucky or unlucky order decides the ranking. Same default as the anomaly
     * check's own minimum sample size.
     */
    public const int MIN_SENT_FOR_WEAKEST = 20;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly CampaignOutcomeLogger $campaignOutcomeLogger,
        private readonly CronQueueHealth $cronQueueHealth
    ) {
    }

    /**
     * @return array{
     *     sent: int,
     *     converted: int,
     *     conversion_rate: float,
     *     revenue: float,
     *     best: array{name: string, sent: int, converted: int, revenue: float}|null,
     *     weakest: array{name: string, sent: int, conversion_rate: float}|null,
     *     alerts: string[]
     * }
     */
    public function build(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $stats = $this->campaignOutcomeLogger->getStatsForWindow($from, $to);

        $sent = 0;
        $best = null;
        foreach ($stats as $row) {
            $sent += $row['sent'];
            if ($row['revenue'] > 0 && ($best === null || $row['revenue'] > $best['revenue'])) {
                $best = $row;
            }
        }

        // Each order once, even when more than one campaign reached the customer before it.
        $totals = $this->campaignOutcomeLogger->getOrderTotalsForWindow($from, $to);

        $weakest = null;
        $qualifying = array_filter($stats, static fn (array $row): bool => $row['sent'] >= self::MIN_SENT_FOR_WEAKEST);
        if (count($qualifying) > 1) {
            foreach ($qualifying as $row) {
                if ($best !== null && $row['campaign_id'] === $best['campaign_id']) {
                    continue;
                }
                if ($weakest === null || $row['conversion_rate'] < $weakest['conversion_rate']) {
                    $weakest = $row;
                }
            }
        }

        $names = $this->campaignNames(array_filter([$best['campaign_id'] ?? null, $weakest['campaign_id'] ?? null]));

        return [
            'sent' => $sent,
            'converted' => $totals['orders'],
            'conversion_rate' => $sent > 0 ? round($totals['orders'] / $sent * 100, 1) : 0.0,
            'revenue' => $totals['revenue'],
            'best' => $best === null ? null : [
                'name' => $names[$best['campaign_id']] ?? sprintf('#%d', $best['campaign_id']),
                'sent' => $best['sent'],
                'converted' => $best['converted'],
                'revenue' => $best['revenue'],
            ],
            'weakest' => $weakest === null ? null : [
                'name' => $names[$weakest['campaign_id']] ?? sprintf('#%d', $weakest['campaign_id']),
                'sent' => $weakest['sent'],
                'conversion_rate' => $weakest['conversion_rate'],
            ],
            'alerts' => $this->alerts($from, $to),
        ];
    }

    /**
     * @param int[] $campaignIds
     * @return array<int, string>
     */
    private function campaignNames(array $campaignIds): array
    {
        if ($campaignIds === []) {
            return [];
        }

        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->resourceConnection->getTableName('ordo_campaign'), ['entity_id', 'name'])
            ->where('entity_id IN (?)', $campaignIds);

        $names = [];
        foreach ($connection->fetchPairs($select) as $id => $name) {
            $names[(int) $id] = is_scalar($name) ? (string) $name : '';
        }

        return $names;
    }

    /**
     * @return string[]
     */
    private function alerts(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->resourceConnection->getTableName('ordo_anomaly_alert'), ['message'])
            ->where('detected_at >= ?', $from->format('Y-m-d H:i:s'))
            ->where('detected_at < ?', $to->format('Y-m-d H:i:s'))
            ->order('detected_at ASC');

        $alerts = [];
        foreach ($connection->fetchCol($select) as $message) {
            if (is_scalar($message)) {
                $alerts[] = (string) $message;
            }
        }

        $stuck = $this->cronQueueHealth->countStuckQueueMessages();
        if ($stuck > 0) {
            $alerts[] = (string) __(
                '%1 queued campaign messages have been waiting for more than %2 minutes.'
                    . ' Check that the Ordo queue consumers are running.',
                $stuck,
                CronQueueHealth::QUEUE_STUCK_AFTER_MINUTES
            );
        }

        return $alerts;
    }
}
