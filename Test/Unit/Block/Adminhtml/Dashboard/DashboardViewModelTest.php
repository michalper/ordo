<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Block\Adminhtml\Dashboard;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Pricing\Helper\Data as PricingHelper;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Api\Data\CampaignTriggerInterface;
use Ordo\Automation\Block\Adminhtml\Dashboard\DashboardViewModel;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Campaign;
use Ordo\Automation\Model\Campaign\TypeMenu;
use Ordo\Automation\Model\CampaignOutcomeLogger;
use Ordo\Automation\Model\Clv\ClvCalculator;
use Ordo\Automation\Model\Cron\CronRunLog;
use Ordo\Automation\Model\LoyaltyTierCalculator;
use Ordo\Automation\Model\ResourceModel\Anomaly\AnomalyAlert\Collection as AnomalyAlertCollection;
use Ordo\Automation\Model\ResourceModel\Anomaly\AnomalyAlert\CollectionFactory as AnomalyAlertCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Campaign\Collection as CampaignCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\CollectionFactory as CampaignCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\Collection as CampaignTriggerCollection;
use Ordo\Automation\Model\ResourceModel\Campaign\Trigger\CollectionFactory as CampaignTriggerCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Cron\CronRunLog\Collection as CronRunLogCollection;
use Ordo\Automation\Model\ResourceModel\Cron\CronRunLog\CollectionFactory as CronRunLogCollectionFactory;
use Ordo\Automation\Model\ResourceModel\FreeGiftOffer\Collection as FreeGiftOfferCollection;
use Ordo\Automation\Model\ResourceModel\FreeGiftOffer\CollectionFactory as FreeGiftOfferCollectionFactory;
use Ordo\Automation\Model\ResourceModel\OrderApproval\Collection as OrderApprovalCollection;
use Ordo\Automation\Model\ResourceModel\OrderApproval\CollectionFactory as OrderApprovalCollectionFactory;
use Ordo\Automation\Model\ResourceModel\Referral\Collection as ReferralCollection;
use Ordo\Automation\Model\ResourceModel\Referral\CollectionFactory as ReferralCollectionFactory;
use Ordo\Automation\Model\ResourceModel\ReorderCycle\Collection as ReorderCycleCollection;
use Ordo\Automation\Model\ResourceModel\ReorderCycle\CollectionFactory as ReorderCycleCollectionFactory;
use Ordo\Automation\Model\TriggerOutcomeLogger;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

class DashboardViewModelTest extends TestCase
{
    private function makeViewModel(
        ?CampaignCollectionFactory $campaignCollectionFactory = null,
        ?ReorderCycleCollectionFactory $reorderCycleCollectionFactory = null,
        ?FreeGiftOfferCollectionFactory $freeGiftOfferCollectionFactory = null,
        ?CampaignTriggerCollectionFactory $campaignTriggerCollectionFactory = null,
        ?TriggerOutcomeLogger $triggerOutcomeLogger = null,
        ?CampaignOutcomeLogger $campaignOutcomeLogger = null,
        ?PricingHelper $pricingHelper = null,
        ?LoyaltyTierCalculator $loyaltyTierCalculator = null,
        ?Config $config = null,
        ?StoreManagerInterface $storeManager = null,
        ?CacheInterface $cache = null,
        ?OrderApprovalCollectionFactory $orderApprovalCollectionFactory = null,
        ?CronRunLogCollectionFactory $cronRunLogCollectionFactory = null,
        ?ClvCalculator $clvCalculator = null,
        ?AnomalyAlertCollectionFactory $anomalyAlertCollectionFactory = null,
        ?ReferralCollectionFactory $referralCollectionFactory = null
    ): DashboardViewModel {
        $typeMenu = $this->createStub(TypeMenu::class);
        $typeMenu->method('getTriggerLabels')->willReturn([
            CampaignTriggerInterface::TRIGGER_ORDER_PLACED => 'Order Placed',
            CampaignTriggerInterface::TRIGGER_TAG_ADDED => 'Tag Added',
        ]);

        $pricingHelper ??= $this->createStub(PricingHelper::class);
        $pricingHelper->method('currency')->willReturnCallback(
            fn (float $amount): string => '$' . number_format($amount, 2)
        );

        $cache ??= $this->createStub(CacheInterface::class);
        $cache->method('load')->willReturn(false);

        return new DashboardViewModel(
            $campaignCollectionFactory ?? $this->createStub(CampaignCollectionFactory::class),
            $campaignTriggerCollectionFactory ?? $this->createStub(CampaignTriggerCollectionFactory::class),
            $reorderCycleCollectionFactory ?? $this->createStub(ReorderCycleCollectionFactory::class),
            $freeGiftOfferCollectionFactory ?? $this->createStub(FreeGiftOfferCollectionFactory::class),
            $triggerOutcomeLogger ?? $this->createStub(TriggerOutcomeLogger::class),
            $campaignOutcomeLogger ?? $this->createStub(CampaignOutcomeLogger::class),
            $pricingHelper,
            $loyaltyTierCalculator ?? $this->createStub(LoyaltyTierCalculator::class),
            $config ?? $this->createStub(Config::class),
            $storeManager ?? $this->createStub(StoreManagerInterface::class),
            $cache,
            $orderApprovalCollectionFactory ?? $this->createStub(OrderApprovalCollectionFactory::class),
            $cronRunLogCollectionFactory ?? $this->createStub(CronRunLogCollectionFactory::class),
            $clvCalculator ?? $this->createStub(ClvCalculator::class),
            $anomalyAlertCollectionFactory ?? $this->createStub(AnomalyAlertCollectionFactory::class),
            $referralCollectionFactory ?? $this->createStub(ReferralCollectionFactory::class),
            $typeMenu
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetCampaignsOrdersByEntityIdDescending(): void
    {
        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getEntityId')->willReturn(5);

        $collection = $this->createMock(CampaignCollection::class);
        $collection->expects(self::once())->method('setOrder')->with('entity_id', 'DESC');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$campaign]));

        $campaignCollectionFactory = $this->createStub(CampaignCollectionFactory::class);
        $campaignCollectionFactory->method('create')->willReturn($collection);

        $triggerCollection = $this->createStub(CampaignTriggerCollection::class);
        $triggerCollection->method('getIterator')->willReturn(new \ArrayIterator([]));

        $campaignTriggerCollectionFactory = $this->createStub(CampaignTriggerCollectionFactory::class);
        $campaignTriggerCollectionFactory->method('create')->willReturn($triggerCollection);

        $viewModel = $this->makeViewModel($campaignCollectionFactory, null, null, $campaignTriggerCollectionFactory);

        self::assertSame([$campaign], $viewModel->getCampaigns());
    }

    public function testGetCampaignsReturnsEmptyArrayWithoutQueryingTriggerLabels(): void
    {
        $collection = $this->createStub(CampaignCollection::class);
        $collection->method('getIterator')->willReturn(new \ArrayIterator([]));

        $campaignCollectionFactory = $this->createStub(CampaignCollectionFactory::class);
        $campaignCollectionFactory->method('create')->willReturn($collection);

        $campaignTriggerCollectionFactory = $this->createMock(CampaignTriggerCollectionFactory::class);
        $campaignTriggerCollectionFactory->expects(self::never())->method('create');

        $viewModel = $this->makeViewModel($campaignCollectionFactory, null, null, $campaignTriggerCollectionFactory);

        self::assertSame([], $viewModel->getCampaigns());
    }

    public function testGetCampaignsLoadsTriggerLabelsForAllCampaignsInOneQuery(): void
    {
        $campaignOne = $this->createStub(Campaign::class);
        $campaignOne->method('getEntityId')->willReturn(5);

        $campaignTwo = $this->createStub(Campaign::class);
        $campaignTwo->method('getEntityId')->willReturn(9);

        $collection = $this->createStub(CampaignCollection::class);
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$campaignOne, $campaignTwo]));

        $campaignCollectionFactory = $this->createStub(CampaignCollectionFactory::class);
        $campaignCollectionFactory->method('create')->willReturn($collection);

        $triggerForFive = $this->createStub(\Ordo\Automation\Model\CampaignTrigger::class);
        $triggerForFive->method('getCampaignId')->willReturn(5);
        $triggerForFive->method('getTriggerEvent')->willReturn(CampaignTriggerInterface::TRIGGER_ORDER_PLACED);

        $triggerForNine = $this->createStub(\Ordo\Automation\Model\CampaignTrigger::class);
        $triggerForNine->method('getCampaignId')->willReturn(9);
        $triggerForNine->method('getTriggerEvent')->willReturn(CampaignTriggerInterface::TRIGGER_TAG_ADDED);

        $triggerCollection = $this->createMock(CampaignTriggerCollection::class);
        $triggerCollection->expects(self::once())->method('addFieldToFilter')
            ->with('campaign_id', ['in' => [5, 9]]);
        $triggerCollection->method('getIterator')->willReturn(new \ArrayIterator([$triggerForFive, $triggerForNine]));

        $campaignTriggerCollectionFactory = $this->createStub(CampaignTriggerCollectionFactory::class);
        $campaignTriggerCollectionFactory->method('create')->willReturn($triggerCollection);

        $viewModel = $this->makeViewModel($campaignCollectionFactory, null, null, $campaignTriggerCollectionFactory);
        $viewModel->getCampaigns();

        self::assertSame('Order Placed', $viewModel->getTriggerLabelsForCampaign(5));
        self::assertSame('Tag Added', $viewModel->getTriggerLabelsForCampaign(9));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetTotalCampaignCount(): void
    {
        $collection = $this->createMock(CampaignCollection::class);
        $collection->method('getSize')->willReturn(3);

        $campaignCollectionFactory = $this->createStub(CampaignCollectionFactory::class);
        $campaignCollectionFactory->method('create')->willReturn($collection);

        $viewModel = $this->makeViewModel($campaignCollectionFactory);

        self::assertSame(3, $viewModel->getTotalCampaignCount());
    }

    public function testGetTotalCampaignCountOnCacheHitSkipsCollectionQuery(): void
    {
        $collection = $this->createMock(CampaignCollection::class);
        $collection->expects(self::never())->method('getSize');

        $campaignCollectionFactory = $this->createStub(CampaignCollectionFactory::class);
        $campaignCollectionFactory->method('create')->willReturn($collection);

        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('load')->with('ordo_dashboard_count_total_campaign')->willReturn('9');
        $cache->expects(self::never())->method('save');

        $viewModel = $this->makeViewModel($campaignCollectionFactory, cache: $cache);

        self::assertSame(9, $viewModel->getTotalCampaignCount());
    }

    public function testGetTotalCampaignCountOnCacheMissComputesAndStores(): void
    {
        $collection = $this->createMock(CampaignCollection::class);
        $collection->expects(self::once())->method('getSize')->willReturn(3);

        $campaignCollectionFactory = $this->createStub(CampaignCollectionFactory::class);
        $campaignCollectionFactory->method('create')->willReturn($collection);

        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('load')->with('ordo_dashboard_count_total_campaign')->willReturn(false);
        $cache->expects(self::once())->method('save')->with('3', 'ordo_dashboard_count_total_campaign', [], 60);

        $viewModel = $this->makeViewModel($campaignCollectionFactory, cache: $cache);

        self::assertSame(3, $viewModel->getTotalCampaignCount());
    }

    public function testGetEnabledCampaignCountFilters(): void
    {
        $collection = $this->createMock(CampaignCollection::class);
        $collection->expects(self::once())->method('addFieldToFilter')->with('enabled', '1');
        $collection->method('getSize')->willReturn(2);

        $campaignCollectionFactory = $this->createStub(CampaignCollectionFactory::class);
        $campaignCollectionFactory->method('create')->willReturn($collection);

        $viewModel = $this->makeViewModel($campaignCollectionFactory);

        self::assertSame(2, $viewModel->getEnabledCampaignCount());
    }

    public function testGetReorderCycleCount(): void
    {
        $reorderCollection = $this->createStub(ReorderCycleCollection::class);
        $reorderCollection->method('getSize')->willReturn(7);

        $reorderCycleCollectionFactory = $this->createStub(ReorderCycleCollectionFactory::class);
        $reorderCycleCollectionFactory->method('create')->willReturn($reorderCollection);

        $viewModel = $this->makeViewModel(null, $reorderCycleCollectionFactory);

        self::assertSame(7, $viewModel->getReorderCycleCount());
    }

    public function testGetFreeGiftOfferCount(): void
    {
        $offerCollection = $this->createStub(FreeGiftOfferCollection::class);
        $offerCollection->method('getSize')->willReturn(4);

        $freeGiftOfferCollectionFactory = $this->createStub(FreeGiftOfferCollectionFactory::class);
        $freeGiftOfferCollectionFactory->method('create')->willReturn($offerCollection);

        $viewModel = $this->makeViewModel(null, null, $freeGiftOfferCollectionFactory);

        self::assertSame(4, $viewModel->getFreeGiftOfferCount());
    }

    public function testGetTriggerLabelReturnsKnownLabel(): void
    {
        $viewModel = $this->makeViewModel();

        self::assertSame('Order Placed', $viewModel->getTriggerLabel(CampaignTriggerInterface::TRIGGER_ORDER_PLACED));
    }

    public function testGetTriggerLabelFallsBackToRawValue(): void
    {
        $viewModel = $this->makeViewModel();

        self::assertSame('unknown_trigger', $viewModel->getTriggerLabel('unknown_trigger'));
    }

    public function testGetTriggerLabelsForCampaignJoinsAllLabels(): void
    {
        $triggerOne = $this->createStub(\Ordo\Automation\Model\CampaignTrigger::class);
        $triggerOne->method('getTriggerEvent')->willReturn(CampaignTriggerInterface::TRIGGER_ORDER_PLACED);

        $triggerTwo = $this->createStub(\Ordo\Automation\Model\CampaignTrigger::class);
        $triggerTwo->method('getTriggerEvent')->willReturn(CampaignTriggerInterface::TRIGGER_TAG_ADDED);

        $triggerOne->method('getCampaignId')->willReturn(5);
        $triggerTwo->method('getCampaignId')->willReturn(5);

        $collection = $this->createMock(CampaignTriggerCollection::class);
        $collection->expects(self::once())->method('addFieldToFilter')->with('campaign_id', ['in' => [5]]);
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$triggerOne, $triggerTwo]));

        $campaignTriggerCollectionFactory = $this->createStub(CampaignTriggerCollectionFactory::class);
        $campaignTriggerCollectionFactory->method('create')->willReturn($collection);

        $viewModel = $this->makeViewModel(null, null, null, $campaignTriggerCollectionFactory);

        self::assertSame('Order Placed, Tag Added', $viewModel->getTriggerLabelsForCampaign(5));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetTriggerLabelsForCampaignFallsBackWhenEmpty(): void
    {
        $collection = $this->createMock(CampaignTriggerCollection::class);
        $collection->method('addFieldToFilter');
        $collection->method('getIterator')->willReturn(new \ArrayIterator([]));

        $campaignTriggerCollectionFactory = $this->createStub(CampaignTriggerCollectionFactory::class);
        $campaignTriggerCollectionFactory->method('create')->willReturn($collection);

        $viewModel = $this->makeViewModel(null, null, null, $campaignTriggerCollectionFactory);

        self::assertSame('No trigger configured', $viewModel->getTriggerLabelsForCampaign(5));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetCampaignCountsByTriggerCountsEveryTriggerInOneQuery(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('reset')->with(Select::COLUMNS)->willReturnSelf();
        $select->expects(self::once())->method('columns')
            ->with(['trigger_event', 'campaigns' => 'COUNT(*)'])->willReturnSelf();
        $select->expects(self::once())->method('group')->with('trigger_event')->willReturnSelf();
        $select->expects(self::once())->method('order')
            ->with(['campaigns DESC', 'trigger_event ASC'])->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('fetchPairs')->with($select)
            ->willReturn(['order_placed' => '3', 'segment_joined' => '1']);

        $collection = $this->createStub(CampaignTriggerCollection::class);
        $collection->method('getSelect')->willReturn($select);
        $collection->method('getConnection')->willReturn($connection);

        $campaignTriggerCollectionFactory = $this->createStub(CampaignTriggerCollectionFactory::class);
        $campaignTriggerCollectionFactory->method('create')->willReturn($collection);

        $viewModel = $this->makeViewModel(null, null, null, $campaignTriggerCollectionFactory);

        self::assertSame(['order_placed' => 3, 'segment_joined' => 1], $viewModel->getCampaignCountsByTrigger());
    }

    public function testGetTriggerOutcomeLabelReturnsKnownLabel(): void
    {
        $viewModel = $this->makeViewModel();

        self::assertSame(
            ['Reorder Reminder', 'Offer Expiry', 'Credit Limit Alert', 'Order Approval', 'Win-Back'],
            array_map($viewModel->getTriggerOutcomeLabel(...), [
                TriggerOutcomeLogger::TRIGGER_REORDER_REMINDER,
                TriggerOutcomeLogger::TRIGGER_OFFER_EXPIRY,
                TriggerOutcomeLogger::TRIGGER_CREDIT_LIMIT_ALERT,
                TriggerOutcomeLogger::TRIGGER_ORDER_APPROVAL,
                TriggerOutcomeLogger::TRIGGER_WIN_BACK,
            ])
        );
    }

    public function testGetTriggerOutcomeLabelFallsBackToRawValue(): void
    {
        $viewModel = $this->makeViewModel();

        self::assertSame('unknown_trigger', $viewModel->getTriggerOutcomeLabel('unknown_trigger'));
    }

    public function testGetTriggerStatsReturnsRowForEveryFixedTrigger(): void
    {
        $triggerOutcomeLogger = $this->createStub(TriggerOutcomeLogger::class);
        $triggerOutcomeLogger->method('getStats')->willReturn([
            TriggerOutcomeLogger::TRIGGER_WIN_BACK => [
                'sent' => 4,
                'responded' => 1,
                'response_rate' => 25.0,
                'recovered_revenue' => 149.99,
            ],
        ]);

        $viewModel = $this->makeViewModel(null, null, null, null, $triggerOutcomeLogger);

        $stats = $viewModel->getTriggerStats();

        self::assertCount(5, $stats);
        self::assertSame(
            [
                'label' => 'Win-Back',
                'sent' => 4,
                'responded' => 1,
                'response_rate' => 25.0,
                'recovered_revenue' => 149.99,
                'recovered_revenue_formatted' => '$149.99',
            ],
            $stats[TriggerOutcomeLogger::TRIGGER_WIN_BACK]
        );
        self::assertSame(
            [
                'label' => 'Reorder Reminder',
                'sent' => 0,
                'responded' => 0,
                'response_rate' => 0.0,
                'recovered_revenue' => 0.0,
                'recovered_revenue_formatted' => '$0.00',
            ],
            $stats[TriggerOutcomeLogger::TRIGGER_REORDER_REMINDER]
        );
    }

    public function testGetCampaignFunnelSummarySumsSendsAndCountsEachOrderOnce(): void
    {
        $campaignOutcomeLogger = $this->createStub(CampaignOutcomeLogger::class);
        $campaignOutcomeLogger->method('getStats')->willReturn([
            ['campaign_id' => 5, 'variant' => 'a', 'sent' => 4, 'converted' => 1, 'conversion_rate' => 25.0, 'revenue' => 100.0],
            ['campaign_id' => 5, 'variant' => 'b', 'sent' => 6, 'converted' => 3, 'conversion_rate' => 50.0, 'revenue' => 200.0],
        ]);
        $campaignOutcomeLogger->method('getOrderTotals')->willReturn(['orders' => 3, 'revenue' => 200.0]);

        $viewModel = $this->makeViewModel(null, null, null, null, null, $campaignOutcomeLogger);

        self::assertSame(
            ['sent' => 10, 'converted' => 3, 'conversion_rate' => 30.0, 'revenue' => 200.0],
            $viewModel->getCampaignFunnelSummary()
        );
    }

    public function testGetCampaignFunnelSummaryWithNoSendsReturnsZeroedStats(): void
    {
        $campaignOutcomeLogger = $this->createStub(CampaignOutcomeLogger::class);
        $campaignOutcomeLogger->method('getStats')->willReturn([]);
        $campaignOutcomeLogger->method('getOrderTotals')->willReturn(['orders' => 0, 'revenue' => 0.0]);

        $viewModel = $this->makeViewModel(null, null, null, null, null, $campaignOutcomeLogger);

        self::assertSame(
            ['sent' => 0, 'converted' => 0, 'conversion_rate' => 0.0, 'revenue' => 0.0],
            $viewModel->getCampaignFunnelSummary()
        );
    }

    public function testGetLoyaltyTierDistributionReturnsOneRowPerTierInOrder(): void
    {
        $loyaltyTierCalculator = $this->createStub(LoyaltyTierCalculator::class);
        $loyaltyTierCalculator->method('getAllTiers')->willReturn(['bronze', 'silver', 'gold']);
        $loyaltyTierCalculator->method('getTierLabel')->willReturnMap([
            ['bronze', 'Bronze'],
            ['silver', 'Silver'],
            ['gold', 'Gold'],
        ]);
        $loyaltyTierCalculator->method('getTierDistribution')->willReturn([
            'bronze' => 40,
            'silver' => 7,
            'gold' => 3,
        ]);

        $viewModel = $this->makeViewModel(loyaltyTierCalculator: $loyaltyTierCalculator);

        self::assertSame(
            [
                ['tier' => 'bronze', 'label' => 'Bronze', 'count' => 40],
                ['tier' => 'silver', 'label' => 'Silver', 'count' => 7],
                ['tier' => 'gold', 'label' => 'Gold', 'count' => 3],
            ],
            $viewModel->getLoyaltyTierDistribution()
        );
    }

    public function testCampaignOutcomeStatsAreCachedForAMinuteOnAMiss(): void
    {
        $stats = [
            ['campaign_id' => 5, 'variant' => null, 'sent' => 4, 'converted' => 1, 'conversion_rate' => 25.0, 'revenue' => 100.5],
        ];
        $campaignOutcomeLogger = $this->createMock(CampaignOutcomeLogger::class);
        $campaignOutcomeLogger->expects(self::once())->method('getStats')->willReturn($stats);
        $campaignOutcomeLogger->method('getOrderTotals')->willReturn(['orders' => 1, 'revenue' => 100.5]);

        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('load')->with('ordo_dashboard_count_campaign_outcome_totals')->willReturn(false);
        $cache->expects(self::once())->method('save')
            ->with((string) json_encode(['sent' => 4, 'orders' => 1, 'revenue' => 100.5]), 'ordo_dashboard_count_campaign_outcome_totals', [], 60);

        $viewModel = $this->makeViewModel(campaignOutcomeLogger: $campaignOutcomeLogger, cache: $cache);

        self::assertSame(
            ['sent' => 4, 'converted' => 1, 'conversion_rate' => 25.0, 'revenue' => 100.5],
            $viewModel->getCampaignFunnelSummary()
        );
    }

    public function testCampaignOutcomeStatsCacheHitSkipsTheAggregateQuery(): void
    {
        $campaignOutcomeLogger = $this->createMock(CampaignOutcomeLogger::class);
        $campaignOutcomeLogger->expects(self::never())->method('getStats');

        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturn((string) json_encode(['sent' => 10, 'orders' => 4, 'revenue' => 300.25]));
        $cache->expects(self::never())->method('save');

        $viewModel = $this->makeViewModel(campaignOutcomeLogger: $campaignOutcomeLogger, cache: $cache);

        self::assertSame(
            ['sent' => 10, 'converted' => 4, 'conversion_rate' => 40.0, 'revenue' => 300.25],
            $viewModel->getCampaignFunnelSummary()
        );
    }

    public function testAnUnreadableCacheEntryIsRecomputed(): void
    {
        $campaignOutcomeLogger = $this->createMock(CampaignOutcomeLogger::class);
        $campaignOutcomeLogger->expects(self::once())->method('getStats')->willReturn([]);
        $campaignOutcomeLogger->method('getOrderTotals')->willReturn(['orders' => 0, 'revenue' => 0.0]);

        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturn('not json');
        $cache->expects(self::once())->method('save')->with('{"sent":0,"orders":0,"revenue":0.0}', 'ordo_dashboard_count_campaign_outcome_totals', [], 60);

        $viewModel = $this->makeViewModel(campaignOutcomeLogger: $campaignOutcomeLogger, cache: $cache);

        self::assertSame(0, $viewModel->getCampaignFunnelSummary()['sent']);
    }

    public function testTriggerOutcomeStatsAreCachedForAMinuteOnAMiss(): void
    {
        $stats = [TriggerOutcomeLogger::TRIGGER_REORDER_REMINDER => [
            'sent' => 2, 'responded' => 1, 'response_rate' => 50.0, 'recovered_revenue' => 12.5,
        ]];
        $triggerOutcomeLogger = $this->createMock(TriggerOutcomeLogger::class);
        $triggerOutcomeLogger->expects(self::once())->method('getStats')->willReturn($stats);

        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('load')->with('ordo_dashboard_count_trigger_outcome_stats')->willReturn(false);
        $cache->expects(self::once())->method('save')
            ->with((string) json_encode($stats, JSON_PRESERVE_ZERO_FRACTION), 'ordo_dashboard_count_trigger_outcome_stats', [], 60);

        $viewModel = $this->makeViewModel(triggerOutcomeLogger: $triggerOutcomeLogger, cache: $cache);

        self::assertSame(2, $viewModel->getTriggerStats()[TriggerOutcomeLogger::TRIGGER_REORDER_REMINDER]['sent']);
    }

    public function testTriggerOutcomeStatsCacheHitSkipsTheAggregateQuery(): void
    {
        $triggerOutcomeLogger = $this->createMock(TriggerOutcomeLogger::class);
        $triggerOutcomeLogger->expects(self::never())->method('getStats');

        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturn(
            '{"' . TriggerOutcomeLogger::TRIGGER_REORDER_REMINDER . '":{"sent":8,"responded":2,"response_rate":25.0,"recovered_revenue":40.0}}'
        );
        $cache->expects(self::never())->method('save');

        $viewModel = $this->makeViewModel(triggerOutcomeLogger: $triggerOutcomeLogger, cache: $cache);
        $row = $viewModel->getTriggerStats()[TriggerOutcomeLogger::TRIGGER_REORDER_REMINDER];

        self::assertSame([8, 2, 25.0, 40.0], [$row['sent'], $row['responded'], $row['response_rate'], $row['recovered_revenue']]);
    }

    public function testLoyaltyTierDistributionIsCachedForAMinuteOnAMiss(): void
    {
        $loyaltyTierCalculator = $this->createMock(LoyaltyTierCalculator::class);
        $loyaltyTierCalculator->method('getAllTiers')->willReturn(['gold']);
        $loyaltyTierCalculator->method('getTierLabel')->willReturn('Gold');
        $loyaltyTierCalculator->expects(self::once())->method('getTierDistribution')
            ->willReturn(['bronze' => 40, 'silver' => 7, 'gold' => 3]);

        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('load')->with('ordo_dashboard_count_loyalty_tier_distribution')->willReturn(false);
        $cache->expects(self::once())->method('save')
            ->with('{"bronze":40,"silver":7,"gold":3}', 'ordo_dashboard_count_loyalty_tier_distribution', [], 60);

        $viewModel = $this->makeViewModel(loyaltyTierCalculator: $loyaltyTierCalculator, cache: $cache);

        self::assertSame([['tier' => 'gold', 'label' => 'Gold', 'count' => 3]], $viewModel->getLoyaltyTierDistribution());
    }

    public function testLoyaltyTierDistributionCacheHitSkipsTheCounts(): void
    {
        $loyaltyTierCalculator = $this->createMock(LoyaltyTierCalculator::class);
        $loyaltyTierCalculator->method('getAllTiers')->willReturn(['silver']);
        $loyaltyTierCalculator->method('getTierLabel')->willReturn('Silver');
        $loyaltyTierCalculator->expects(self::never())->method('getTierDistribution');

        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturn('{"bronze":1,"silver":9,"gold":0}');
        $cache->expects(self::never())->method('save');

        $viewModel = $this->makeViewModel(loyaltyTierCalculator: $loyaltyTierCalculator, cache: $cache);

        self::assertSame([['tier' => 'silver', 'label' => 'Silver', 'count' => 9]], $viewModel->getLoyaltyTierDistribution());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testIsShoppingFeedEnabledReflectsConfig(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isShoppingFeedEnabled')->willReturn(true);

        self::assertTrue($this->makeViewModel(config: $config)->isShoppingFeedEnabled());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetShoppingFeedUrlBuildsFromStoreBaseUrl(): void
    {
        $store = $this->createStub(\Magento\Store\Model\Store::class);
        $store->method('getBaseUrl')->willReturn('https://example.test/');
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        self::assertSame(
            'https://example.test/ordo/productfeed/index',
            $this->makeViewModel(storeManager: $storeManager)->getShoppingFeedUrl()
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetShoppingFeedUrlReturnsEmptyStringWhenStoreResolutionFails(): void
    {
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willThrowException(new \RuntimeException('no store'));

        self::assertSame('', $this->makeViewModel(storeManager: $storeManager)->getShoppingFeedUrl());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetStuckApprovalCountUsesTheSameCutoffAsTheEscalationCron(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getOrderApprovalEscalationDays')->willReturn(2);

        $collection = $this->createMock(OrderApprovalCollection::class);
        $collection->expects(self::once())->method('addStalePendingFilter')->willReturnSelf();
        $collection->method('getSize')->willReturn(3);

        $orderApprovalCollectionFactory = $this->createStub(OrderApprovalCollectionFactory::class);
        $orderApprovalCollectionFactory->method('create')->willReturn($collection);

        self::assertSame(
            3,
            $this->makeViewModel(
                config: $config,
                orderApprovalCollectionFactory: $orderApprovalCollectionFactory
            )->getStuckApprovalCount()
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetFailedCronCountFiltersToFailureLevelWithinTheLookbackWindow(): void
    {
        $filters = [];
        $collection = $this->createMock(CronRunLogCollection::class);
        $collection->method('addFieldToFilter')->willReturnCallback(
            function (string $field, $condition) use (&$filters, $collection) {
                $filters[$field] = $condition;
                return $collection;
            }
        );
        $collection->method('getSize')->willReturn(2);

        $cronRunLogCollectionFactory = $this->createStub(CronRunLogCollectionFactory::class);
        $cronRunLogCollectionFactory->method('create')->willReturn($collection);

        self::assertSame(
            2,
            $this->makeViewModel(cronRunLogCollectionFactory: $cronRunLogCollectionFactory)->getFailedCronCount()
        );
        self::assertSame(CronRunLog::LEVEL_FAILURE, $filters['level']);
        self::assertArrayHasKey('gteq', $filters['created_at']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetRecentAnomalyAlertCountFiltersToTheLookbackWindow(): void
    {
        $filters = [];
        $collection = $this->createMock(AnomalyAlertCollection::class);
        $collection->method('addFieldToFilter')->willReturnCallback(
            function (string $field, $condition) use (&$filters, $collection) {
                $filters[$field] = $condition;
                return $collection;
            }
        );
        $collection->method('getSize')->willReturn(4);

        $anomalyAlertCollectionFactory = $this->createStub(AnomalyAlertCollectionFactory::class);
        $anomalyAlertCollectionFactory->method('create')->willReturn($collection);

        $config = $this->createStub(Config::class);
        $config->method('getAnomalyLookbackDays')->willReturn(7);

        self::assertSame(
            4,
            $this->makeViewModel(
                config: $config,
                anomalyAlertCollectionFactory: $anomalyAlertCollectionFactory
            )->getRecentAnomalyAlertCount()
        );
        self::assertArrayHasKey('gteq', $filters['detected_at']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetFlaggedReferralCountFiltersToDuplicateIpFlag(): void
    {
        $filters = [];
        $collection = $this->createMock(ReferralCollection::class);
        $collection->method('addFieldToFilter')->willReturnCallback(
            function (string $field, $condition) use (&$filters, $collection) {
                $filters[$field] = $condition;
                return $collection;
            }
        );
        $collection->method('getSize')->willReturn(2);

        $referralCollectionFactory = $this->createStub(ReferralCollectionFactory::class);
        $referralCollectionFactory->method('create')->willReturn($collection);

        self::assertSame(
            2,
            $this->makeViewModel(
                referralCollectionFactory: $referralCollectionFactory
            )->getFlaggedReferralCount()
        );
        self::assertSame('1', $filters['duplicate_ip_flag']);
    }

    public function testGetAverageClvScoreDelegatesToClvCalculator(): void
    {
        $clvCalculator = $this->createMock(ClvCalculator::class);
        $clvCalculator->expects(self::once())->method('getAverageClvScore')->willReturn(1234.5);

        self::assertSame(1234.5, $this->makeViewModel(clvCalculator: $clvCalculator)->getAverageClvScore());
    }

    public function testGetAverageClvScorePassesThroughNotCalculatedYet(): void
    {
        $clvCalculator = $this->createMock(ClvCalculator::class);
        $clvCalculator->expects(self::once())->method('getAverageClvScore')->willReturn(null);

        self::assertNull($this->makeViewModel(clvCalculator: $clvCalculator)->getAverageClvScore());
    }
}
