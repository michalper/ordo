<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Store\Api\Data\StoreInterface;
use Ordo\Automation\Cron\SendWeeklyOwnerSummary;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Model\OwnerSummary\WeeklyOwnerSummary;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class SendWeeklyOwnerSummaryTest extends TestCase
{
    use MakesCronRunLoggerTrait;

    private WeeklyOwnerSummary&MockObject $summary;
    private ReminderEmailSender&MockObject $emailSender;
    private LoggerInterface&MockObject $logger;
    private StoreInterface $store;

    protected function setUp(): void
    {
        $this->summary = $this->createMock(WeeklyOwnerSummary::class);
        $this->emailSender = $this->createMock(ReminderEmailSender::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->store = $this->createStub(StoreInterface::class);
        $this->store->method('getId')->willReturn(3);
        $this->emailSender->method('getStore')->willReturn($this->store);
    }

    public function testSwitchedOffSendsNothing(): void
    {
        $this->summary->expects(self::never())->method('build');
        $this->emailSender->expects(self::never())->method('send');

        $this->cron(false, 'owner@example.test')->execute();
    }

    public function testWithoutARecipientNothingIsBuiltOrSent(): void
    {
        $this->summary->expects(self::never())->method('build');
        $this->emailSender->expects(self::never())->method('send');
        $this->logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: weekly owner summary skipped: no recipient email.');

        $this->cron(true, '')->execute();
    }

    public function testTheLastSevenDaysAreSummedAndMailedInTheBaseCurrency(): void
    {
        $this->summary->expects(self::once())->method('build')->with(
            self::callback(static fn (\DateTimeImmutable $from): bool => abs($from->getTimestamp() - (time() - 7 * 86400)) < 5),
            self::callback(static fn (\DateTimeImmutable $to): bool => abs($to->getTimestamp() - time()) < 5)
        )->willReturn([
            'sent' => 75,
            'converted' => 5,
            'conversion_rate' => 6.7,
            'revenue' => 420.5,
            'best' => ['name' => 'Win-back', 'sent' => 30, 'converted' => 3, 'revenue' => 300.0],
            'weakest' => ['name' => 'Cart', 'sent' => 40, 'conversion_rate' => 5.0],
            'alerts' => ['Campaign #3 revenue dropped 40%'],
        ]);
        $from = gmdate('Y-m-d', time() - 7 * 86400);
        $lastDay = gmdate('Y-m-d', time() - 86400);
        $this->emailSender->expects(self::once())->method('send')->with(
            'ordo_owner_weekly_summary',
            self::identicalTo([
                'sent' => 75,
                'has_sent' => true,
                'converted' => 5,
                'conversion_rate' => 6.7,
                'revenue' => 'EUR 420.50',
                'has_best' => true,
                'best_name' => 'Win-back',
                'best_sent' => 30,
                'best_converted' => 3,
                'best_revenue' => 'EUR 300.00',
                'has_weakest' => true,
                'weakest_name' => 'Cart',
                'weakest_sent' => 40,
                'weakest_rate' => 5.0,
                'has_alerts' => true,
                'alerts' => [['text' => 'Campaign #3 revenue dropped 40%']],
                'period' => $from . ' – ' . $lastDay,
            ]),
            'owner@example.test',
            '',
            $this->store
        );
        $this->logger->expects(self::once())->method('info')->with('Ordo_Automation: sent the weekly owner summary.');

        $this->cron(true, 'owner@example.test')->execute();
    }

    public function testAQuietWeekStillSendsWithItsFlagsOff(): void
    {
        $this->summary->method('build')->willReturn([
            'sent' => 0,
            'converted' => 0,
            'conversion_rate' => 0.0,
            'revenue' => 0.0,
            'best' => null,
            'weakest' => null,
            'alerts' => [],
        ]);
        $this->emailSender->expects(self::once())->method('send')->with(
            'ordo_owner_weekly_summary',
            self::callback(static fn (array $vars): bool => $vars['has_sent'] === false
                && $vars['has_best'] === false
                && $vars['has_weakest'] === false
                && $vars['has_alerts'] === false
                && $vars['best_name'] === ''
                && $vars['weakest_name'] === ''
                && $vars['best_revenue'] === 'EUR 0.00'
                && $vars['alerts'] === [])
        );

        $this->cron(true, 'owner@example.test', null)->execute();
    }

    public function testAFailedSendIsLoggedNotThrown(): void
    {
        $this->summary->method('build')->willThrowException(new \RuntimeException('db gone'));
        $this->logger->expects(self::once())->method('error');
        $this->logger->expects(self::never())->method('info');

        $this->cron(true, 'owner@example.test')->execute();
    }

    private function cron(bool $enabled, string $recipient, ?string $baseCurrency = 'EUR'): SendWeeklyOwnerSummary
    {
        $config = $this->createStub(Config::class);
        $config->method('isOwnerSummaryEnabled')->willReturn($enabled);
        $config->method('getOwnerSummaryRecipient')->willReturn($recipient);

        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnMap([['currency/options/base', 'default', null, $baseCurrency]]);

        $priceCurrency = $this->createMock(PriceCurrencyInterface::class);
        $priceCurrency->method('format')->willReturnCallback(
            static fn (float $amount, bool $container, int $precision, $scope, ?string $currency): string => $scope === 3
                && $container === false
                && $precision === 2
                ? sprintf('%s %.2f', $currency ?? 'EUR', $amount)
                : 'wrong arguments'
        );

        return new SendWeeklyOwnerSummary(
            $config,
            $this->summary,
            $this->emailSender,
            $this->makeCronRunLogger($this->logger),
            $priceCurrency,
            $scopeConfig
        );
    }
}
