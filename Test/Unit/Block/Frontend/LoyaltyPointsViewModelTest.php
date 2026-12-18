<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Block\Frontend;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\UrlInterface;
use Ordo\Automation\Block\Frontend\LoyaltyPointsViewModel;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\LoyaltyPointsManager;
use Ordo\Automation\Model\ReferralManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LoyaltyPointsViewModelTest extends TestCase
{
    /**
     * @return array<string, array{int, int, int, int, bool}>
     */
    public static function redemptionProvider(): array
    {
        return [
            'enough points' => [150, 100, 8, 100, true],
            'exactly the cost' => [100, 100, 8, 100, true],
            'one point short' => [99, 100, 8, 100, false],
            'no rule configured' => [500, 100, 0, 0, false],
            'no cost configured' => [500, 0, 8, 0, false],
        ];
    }

    #[DataProvider('redemptionProvider')]
    public function testRedemptionNeedsARuleACostAndEnoughPoints(
        int $balance,
        int $cost,
        int $ruleId,
        int $expectedCost,
        bool $canRedeem
    ): void {
        $manager = $this->createStub(LoyaltyPointsManager::class);
        $manager->method('getBalance')->willReturnMap([[240, $balance]]);
        $config = $this->createStub(Config::class);
        $config->method('getLoyaltyPointsRedemptionCost')->willReturn($cost);
        $config->method('getLoyaltyPointsRedemptionRuleId')->willReturn($ruleId);

        $viewModel = $this->viewModel($manager, $this->createStub(ReferralManager::class), $config);

        self::assertSame($balance, $viewModel->getBalance());
        self::assertSame($expectedCost, $viewModel->getRedemptionCost());
        self::assertSame($canRedeem, $viewModel->canRedeem());
    }

    public function testANegativeCostCountsAsNotConfigured(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getLoyaltyPointsRedemptionCost')->willReturn(-5);
        $config->method('getLoyaltyPointsRedemptionRuleId')->willReturn(8);

        $viewModel = $this->viewModel(
            $this->createStub(LoyaltyPointsManager::class),
            $this->createStub(ReferralManager::class),
            $config
        );

        self::assertSame(0, $viewModel->getRedemptionCost());
        self::assertFalse($viewModel->canRedeem());
    }

    public function testHistoryRowsAreDescribedForTheCustomer(): void
    {
        $manager = $this->createMock(LoyaltyPointsManager::class);
        $manager->expects(self::once())->method('getHistory')->with(240, 50)->willReturn([
            ['type' => 'redeem', 'points_delta' => -100, 'created_at' => '2026-12-18 13:00:00',
                'order_increment_id' => null, 'coupon_code' => 'LOYALTY-ABC'],
            ['type' => 'expire', 'points_delta' => -20, 'created_at' => '2026-12-15 00:00:00',
                'order_increment_id' => null, 'coupon_code' => null],
            ['type' => 'earn', 'points_delta' => 30, 'created_at' => '2026-12-12 09:00:00',
                'order_increment_id' => null, 'coupon_code' => null],
            ['type' => 'earn', 'points_delta' => 120, 'created_at' => '2026-12-10 10:00:00',
                'order_increment_id' => '000000045', 'coupon_code' => null],
        ]);

        $history = $this->viewModel(
            $manager,
            $this->createStub(ReferralManager::class),
            $this->createStub(Config::class)
        )->getHistory();

        self::assertSame(
            [
                ['2026-12-18 13:00:00', 'Redeemed for coupon LOYALTY-ABC', -100],
                ['2026-12-15 00:00:00', 'Points expired', -20],
                ['2026-12-12 09:00:00', 'Bonus points', 30],
                ['2026-12-10 10:00:00', 'Order #000000045', 120],
            ],
            array_map(static fn (array $row) => [$row['date'], (string) $row['description'], $row['points']], $history)
        );
    }

    public function testTheReferralCodeAndLinkShowOnlyWhenReferralsAreOn(): void
    {
        $referralManager = $this->createMock(ReferralManager::class);
        $referralManager->expects(self::once())->method('getOrCreateCode')->with(240)->willReturn('MIZ28FDP');
        $config = $this->createStub(Config::class);
        $config->method('isReferralEnabled')->willReturnOnConsecutiveCalls(true, false);
        $url = $this->createMock(UrlInterface::class);
        $url->method('getUrl')->with('ordo/referral/track', ['_query' => ['ref' => 'MIZ28FDP']])
            ->willReturn('https://shop.test/ordo/referral/track/?ref=MIZ28FDP');

        $viewModel = $this->viewModel($this->createStub(LoyaltyPointsManager::class), $referralManager, $config, $url);

        self::assertSame(
            ['code' => 'MIZ28FDP', 'url' => 'https://shop.test/ordo/referral/track/?ref=MIZ28FDP'],
            $viewModel->getReferral()
        );
        self::assertNull($viewModel->getReferral());
    }

    private function viewModel(
        LoyaltyPointsManager $manager,
        ReferralManager $referralManager,
        Config $config,
        ?UrlInterface $url = null
    ): LoyaltyPointsViewModel {
        $session = $this->createStub(CustomerSession::class);
        $session->method('getCustomerId')->willReturn('240');

        return new LoyaltyPointsViewModel(
            $session,
            $manager,
            $referralManager,
            $config,
            $url ?? $this->createStub(UrlInterface::class)
        );
    }
}
