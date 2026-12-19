<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Recommendation;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\Recommendation\BestSellerRanking;
use Ordo\Automation\Model\Recommendation\ProductRecommender;
use PHPUnit\Framework\TestCase;

class ProductRecommenderTest extends TestCase
{
    /** @var int[] */
    private array $limitCalls = [];

    private function makeSelect(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('distinct')->willReturnSelf();
        $select->method('columns')->willReturnSelf();
        $select->method('group')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnCallback(function ($count) use ($select) {
            $this->limitCalls[] = $count;
            return $select;
        });

        return $select;
    }

    /**
     * @param string[] $bestSellers the stored best-seller ranking
     */
    private function makeRecommender(AdapterInterface $connection, array $bestSellers = []): ProductRecommender
    {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $bestSellerRanking = $this->createStub(BestSellerRanking::class);
        $bestSellerRanking->method('getRankedSkus')->willReturn($bestSellers);

        return new ProductRecommender($resourceConnection, $bestSellerRanking);
    }

    public function testCoPurchaseSignalIsUsedWhenAvailable(): void
    {
        $this->limitCalls = [];
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturnOnConsecutiveCalls(
            ['SKU-A'],                     // own SKUs
            [101, 102],                    // other customers who also bought SKU-A
            ['SKU-B', 'SKU-C', 'SKU-D', 'SKU-E'] // co-purchased SKUs, ranked
        );

        $recommender = $this->makeRecommender($connection);

        self::assertSame(['SKU-B', 'SKU-C', 'SKU-D', 'SKU-E'], $recommender->getRecommendedSkus(42, 4));
    }

    public function testBestSellerFallbackFillsGapWhenNoCoPurchaseSignal(): void
    {
        $this->limitCalls = [];
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturnOnConsecutiveCalls(
            ['SKU-A'], // own SKUs
            []         // no other customers bought SKU-A -> no co-purchase signal
        );

        $recommender = $this->makeRecommender($connection, ['SKU-X', 'SKU-Y', 'SKU-Z', 'SKU-W']);

        self::assertSame(['SKU-X', 'SKU-Y', 'SKU-Z', 'SKU-W'], $recommender->getRecommendedSkus(42, 4));
    }

    public function testZeroOrderCustomerGetsPureBestSellerFallback(): void
    {
        $this->limitCalls = [];
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturn([]); // no orders at all

        $recommender = $this->makeRecommender($connection, ['SKU-X', 'SKU-Y', 'SKU-Z', 'SKU-W']);

        self::assertSame(['SKU-X', 'SKU-Y', 'SKU-Z', 'SKU-W'], $recommender->getRecommendedSkus(42, 4));
    }

    public function testOtherCustomersScanIsBounded(): void
    {
        $this->limitCalls = [];
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturnOnConsecutiveCalls(
            ['SKU-A'],
            [101, 102],
            ['SKU-B']
        );

        $recommender = $this->makeRecommender($connection);
        $recommender->getRecommendedSkus(42, 4);

        self::assertContains(500, $this->limitCalls);
    }

    public function testReturnsEmptyArrayWhenLimitIsZeroOrLess(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');

        $recommender = $this->makeRecommender($connection);

        self::assertSame([], $recommender->getRecommendedSkus(42, 0));
    }

    /**
     * customerId<=0 skips the "own purchases" lookup entirely (no such customer to look up) and
     * falls straight through to the stored store-wide best-seller ranking — no order query at
     * all.
     */
    public function testFallsBackToBestSellersWhenCustomerIdIsZeroOrLess(): void
    {
        $this->limitCalls = [];
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('fetchCol');

        $recommender = $this->makeRecommender($connection, ['SKU-X', 'SKU-Y']);

        self::assertSame(['SKU-X', 'SKU-Y'], $recommender->getRecommendedSkus(0, 4));
    }

    public function testBestSellerPaddingSkipsOwnAndAlreadyRecommendedSkus(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturnOnConsecutiveCalls(
            ['SKU-A'],   // own SKUs
            [101],       // other customers who also bought SKU-A
            ['SKU-B']    // co-purchased SKUs
        );

        $recommender = $this->makeRecommender($connection, ['SKU-A', 'SKU-B', 'SKU-X', 'SKU-Y', 'SKU-Z']);

        self::assertSame(['SKU-B', 'SKU-X', 'SKU-Y'], $recommender->getRecommendedSkus(42, 3));
    }

    public function testStoredRankingIsNotReadWhenCoPurchaseFillsTheLimit(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($this->makeSelect());
        $connection->method('fetchCol')->willReturnOnConsecutiveCalls(['SKU-A'], [101], ['SKU-B', 'SKU-C']);

        $bestSellerRanking = $this->createMock(BestSellerRanking::class);
        $bestSellerRanking->expects(self::never())->method('getRankedSkus');

        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        $recommender = new ProductRecommender($resourceConnection, $bestSellerRanking);

        self::assertSame(['SKU-B', 'SKU-C'], $recommender->getRecommendedSkus(42, 2));
    }
}
