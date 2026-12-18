<?php
declare(strict_types=1);

namespace Ordo\Automation\Cron;

use Magento\Directory\Model\Currency;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\CronRunLogger;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Model\OwnerSummary\WeeklyOwnerSummary;

/**
 * Monday-morning email to the store owner: what Ordo sent in the last 7 days, the orders and
 * revenue that followed, the best and the weakest campaign, and anything that needs a look.
 * Sent even in a week with no sends at all - a silent week is itself worth knowing about.
 */
class SendWeeklyOwnerSummary
{
    private const string EMAIL_TEMPLATE = 'ordo_owner_weekly_summary';
    private const int DAYS = 7;

    public function __construct(
        private readonly Config $config,
        private readonly WeeklyOwnerSummary $weeklyOwnerSummary,
        private readonly ReminderEmailSender $emailSender,
        private readonly CronRunLogger $cronRunLogger,
        private readonly PriceCurrencyInterface $priceCurrency,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function execute(): void
    {
        if (!$this->config->isOwnerSummaryEnabled()) {
            return;
        }

        $recipient = $this->config->getOwnerSummaryRecipient();
        if ($recipient === '') {
            $this->cronRunLogger->logSummary('weekly owner summary skipped: no recipient email');

            return;
        }

        $to = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $from = $to->modify(sprintf('-%d days', self::DAYS));

        try {
            $summary = $this->weeklyOwnerSummary->build($from, $to);
            $store = $this->emailSender->getStore();
            // Revenue is summed from base_grand_total, so it is shown in the base currency.
            $baseCurrency = $this->scopeConfig->getValue(Currency::XML_PATH_CURRENCY_BASE);
            $money = fn (float $amount): string => $this->priceCurrency->format(
                $amount,
                false,
                PriceCurrencyInterface::DEFAULT_PRECISION,
                $store->getId(),
                is_string($baseCurrency) && $baseCurrency !== '' ? $baseCurrency : null
            );

            // has_* flags, not counts, drive the template's {{if}} blocks: Magento's IfDirective
            // treats an int 0 as truthy under PHP 8 (see Cron\SendSalesRepDigest::sendDigest()).
            $this->emailSender->send(self::EMAIL_TEMPLATE, [
                'sent' => $summary['sent'],
                'has_sent' => $summary['sent'] > 0,
                'converted' => $summary['converted'],
                'conversion_rate' => $summary['conversion_rate'],
                'revenue' => $money($summary['revenue']),
                'has_best' => $summary['best'] !== null,
                'best_name' => $summary['best']['name'] ?? '',
                'best_sent' => $summary['best']['sent'] ?? 0,
                'best_converted' => $summary['best']['converted'] ?? 0,
                'best_revenue' => $money($summary['best']['revenue'] ?? 0.0),
                'has_weakest' => $summary['weakest'] !== null,
                'weakest_name' => $summary['weakest']['name'] ?? '',
                'weakest_sent' => $summary['weakest']['sent'] ?? 0,
                'weakest_rate' => $summary['weakest']['conversion_rate'] ?? 0.0,
                'has_alerts' => $summary['alerts'] !== [],
                // {{for}} skips plain strings, so each alert is wrapped (see SendSalesRepDigest).
                'alerts' => array_map(static fn (string $text): array => ['text' => $text], $summary['alerts']),
                'period' => sprintf('%s – %s', $from->format('Y-m-d'), $to->modify('-1 day')->format('Y-m-d')),
            ], $recipient, '', $store);
        } catch (\Throwable $e) {
            $this->cronRunLogger->logFailure('send weekly owner summary', $e);

            return;
        }

        $this->cronRunLogger->logSummary('sent the weekly owner summary');
    }
}
