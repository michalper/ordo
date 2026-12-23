<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Cron;

use Magento\Framework\FlagManager;
use Ordo\Automation\Cron\TagLoyaltyMilestones;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\CustomerScoreManager;
use Ordo\Automation\Model\CustomerTagManager;
use Ordo\Automation\Model\LoyaltyTierCalculator;
use Ordo\Automation\Model\Rfm\RfmCalculator;
use Ordo\Automation\Test\Unit\Cron\MakesCronRunLoggerTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TagLoyaltyMilestonesTest extends TestCase
{
    use MakesCronRunLoggerTrait;
    use MakesStoreSettingGroupsTrait;

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteSkipsWhenDisabled(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLoyaltyMilestonesEnabled')->willReturn(false);

        $rfmCalculator = $this->createMock(RfmCalculator::class);
        $rfmCalculator->expects(self::never())->method('getAggregatesForAllCustomers');

        $scoreManager = $this->createMock(CustomerScoreManager::class);
        $scoreManager->expects(self::never())->method('getCustomerIdsWithScoreAtLeast');

        (new TagLoyaltyMilestones(
            $config,
            $rfmCalculator,
            $scoreManager,
            $this->createStub(LoyaltyTierCalculator::class),
            $this->createMock(CustomerTagManager::class),
            $this->makeCronRunLogger($this->createStub(LoggerInterface::class)),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter(),
            $this->createStub(FlagManager::class)
        ))->execute();
    }

    public function testExecuteTagsEveryOrderCountMilestoneReached(): void
    {
        // Customer 1 has placed 12 orders - qualifies for 1, 5, and 10, not 25/50.
        // Customer 2 has placed 3 orders - qualifies for 1 only.
        $rfmCalculator = $this->createStub(RfmCalculator::class);
        $rfmCalculator->method('getAggregatesForAllCustomers')->willReturn([
            1 => ['frequency' => 12, 'monetary' => 0.0, 'recency_days' => 1],
            2 => ['frequency' => 3, 'monetary' => 0.0, 'recency_days' => 1],
        ]);

        $scoreManager = $this->createStub(CustomerScoreManager::class);
        $scoreManager->method('getCustomerIdsWithScoreAtLeast')->willReturn([]);

        $calls = [];
        $this->runCron($rfmCalculator, $scoreManager, $this->tiers(100, 100), $calls);

        self::assertSame([
            [[1, 2], 'milestone_order_1'],
            [[1], 'milestone_order_5'],
            [[1], 'milestone_order_10'],
            [[], 'milestone_tier_silver'],
            [[], 'milestone_tier_gold'],
        ], $calls);
    }

    public function testExecuteTagsBothTiersForAGoldCustomer(): void
    {
        $rfmCalculator = $this->createStub(RfmCalculator::class);
        $rfmCalculator->method('getAggregatesForAllCustomers')->willReturn([]);

        $scoreManager = $this->createStub(CustomerScoreManager::class);
        $scoreManager->method('getCustomerIdsWithScoreAtLeast')->willReturnMap([
            [50, [7, 8]],
            [200, [7]],
        ]);

        $calls = [];
        $this->runCron($rfmCalculator, $scoreManager, $this->tiers(50, 200), $calls);

        self::assertSame([[[7, 8], 'milestone_tier_silver'], [[7], 'milestone_tier_gold']], $calls);
    }

    /**
     * LoyaltyTierCalculator::getMinimumScoreForTier() is typed `?int` for any caller, even
     * though neither Helper\Config getter it reads from (both plain `int`, with a default) can
     * actually return null for Silver/Gold today - this proves tagTierMilestones() still
     * degrades correctly (skips that one tier, keeps processing the other) if that ever changed,
     * rather than crashing on a null threshold.
     */
    public function testExecuteSkipsATierWithNoConfiguredThreshold(): void
    {
        $rfmCalculator = $this->createStub(RfmCalculator::class);
        $rfmCalculator->method('getAggregatesForAllCustomers')->willReturn([]);

        $scoreManager = $this->createStub(CustomerScoreManager::class);
        $scoreManager->method('getCustomerIdsWithScoreAtLeast')->willReturnMap([
            [200, [7]],
        ]);

        $calls = [];
        $this->runCron($rfmCalculator, $scoreManager, $this->tiers(null, 200), $calls);

        self::assertSame([[[7], 'milestone_tier_gold']], $calls);
    }

    /**
     * The summary counts only the tags actually added - customers who already had a milestone
     * are left out by CustomerTagManager::addTagToCustomers() itself.
     */
    public function testExecuteLogsHowManyTagsWereAdded(): void
    {
        $rfmCalculator = $this->createStub(RfmCalculator::class);
        $rfmCalculator->method('getAggregatesForAllCustomers')->willReturn([
            3 => ['frequency' => 5, 'monetary' => 0.0, 'recency_days' => 1],
        ]);

        $scoreManager = $this->createStub(CustomerScoreManager::class);
        $scoreManager->method('getCustomerIdsWithScoreAtLeast')->willReturn([3]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Ordo_Automation: tagged 7 new loyalty milestone(s).');

        // Calls in order: 1st order, 5th order, Silver, Gold.
        $calls = [];
        $this->runCron($rfmCalculator, $scoreManager, $this->tiers(100, 200), $calls, $logger, 2, 1, 3, 1);
    }

    /**
     * @param string[] $existingTags
     * @param list<string> $savedStates
     */
    #[DataProvider('runs')]
    public function testOnlyTheFirstRunIsSilent(?string $state, array $existingTags, bool $announce, array $savedStates): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isLoyaltyMilestonesEnabled')->willReturn(true);
        $rfmCalculator = $this->createStub(RfmCalculator::class);
        $rfmCalculator->method('getAggregatesForAllCustomers')->willReturn([
            3 => ['frequency' => 1, 'monetary' => 0.0, 'recency_days' => 1],
        ]);
        $scoreManager = $this->createStub(CustomerScoreManager::class);
        $scoreManager->method('getCustomerIdsWithScoreAtLeast')->willReturn([3]);

        $log = [];
        $flagManager = $this->createStub(FlagManager::class);
        $flagManager->method('getFlagData')->willReturnMap([['ordo_loyalty_milestones_first_run', $state]]);
        $flagManager->method('saveFlag')->willReturnCallback(
            static function (string $code, mixed $value) use (&$log): bool {
                $log[] = "{$code}={$value}";

                return true;
            }
        );
        $tagManager = $this->createStub(CustomerTagManager::class);
        $tagManager->method('searchTags')->willReturnCallback(
            static fn (string $term, int $limit): array => array_slice(
                array_values(array_filter($existingTags, static fn (string $tag): bool => str_contains($tag, $term))),
                0,
                $limit
            )
        );
        $tagManager->method('addTagToCustomers')->willReturnCallback(
            static function (array $customerIds, string $tag, bool $announce) use (&$log): int {
                $log[] = $tag . ($announce ? ' announced' : ' silent');

                return 1;
            }
        );

        (new TagLoyaltyMilestones(
            $config,
            $rfmCalculator,
            $scoreManager,
            $this->tiers(100, 200),
            $tagManager,
            $this->makeCronRunLogger($this->createStub(LoggerInterface::class)),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter(),
            $flagManager
        ))->execute();

        $how = $announce ? ' announced' : ' silent';
        $tags = ["milestone_order_1{$how}", "milestone_tier_silver{$how}", "milestone_tier_gold{$how}"];
        self::assertSame(
            $savedStates === [] ? $tags : [
                "ordo_loyalty_milestones_first_run={$savedStates[0]}",
                ...$tags,
                "ordo_loyalty_milestones_first_run={$savedStates[1]}",
            ],
            $log
        );
    }

    /**
     * @return array<string, array{?string, string[], bool, list<string>}>
     */
    public static function runs(): array
    {
        return [
            'just switched on' => [null, [], false, ['started', 'done']],
            'the first run broke off' => ['started', ['milestone_order_1'], false, ['started', 'done']],
            'every later run' => ['done', [], true, []],
            'order tags from before the flag' => [null, ['milestone_order_1'], true, []],
            'tier tags from before the flag' => [null, ['milestone_tier_gold'], true, []],
        ];
    }

    private function tiers(?int $silver, ?int $gold): LoyaltyTierCalculator
    {
        $loyaltyTierCalculator = $this->createStub(LoyaltyTierCalculator::class);
        $loyaltyTierCalculator->method('getMinimumScoreForTier')->willReturnMap([
            [LoyaltyTierCalculator::SILVER, $silver],
            [LoyaltyTierCalculator::GOLD, $gold],
        ]);

        return $loyaltyTierCalculator;
    }

    /**
     * @param list<array{int[], string}> $calls filled with every addTagToCustomers() call
     * @param int ...$addedPerCall what each addTagToCustomers() call reports, in order; 0 after
     */
    private function runCron(
        RfmCalculator $rfmCalculator,
        CustomerScoreManager $scoreManager,
        LoyaltyTierCalculator $loyaltyTierCalculator,
        array &$calls,
        ?LoggerInterface $logger = null,
        int ...$addedPerCall
    ): void {
        $config = $this->createStub(Config::class);
        $config->method('isLoyaltyMilestonesEnabled')->willReturn(true);

        $flagManager = $this->createStub(FlagManager::class);
        $flagManager->method('getFlagData')->willReturn('done');
        $tagManager = $this->createStub(CustomerTagManager::class);
        $tagManager->method('addTagToCustomers')->willReturnCallback(
            static function (array $customerIds, string $tag) use (&$calls, &$addedPerCall): int {
                $calls[] = [$customerIds, $tag];

                return array_shift($addedPerCall) ?? 0;
            }
        );

        (new TagLoyaltyMilestones(
            $config,
            $rfmCalculator,
            $scoreManager,
            $loyaltyTierCalculator,
            $tagManager,
            $this->makeCronRunLogger($logger ?? $this->createStub(LoggerInterface::class)),
            $this->makeStoreSettingGroups(),
            $this->makeCustomerStoreFilter(),
            $flagManager
        ))->execute();
    }
}
