<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Recommendation;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Ordo\Automation\Model\Recommendation\BestSellerRanking;
use Ordo\Automation\Model\Recommendation\CoPurchaseIndex;
use Ordo\Automation\Model\Recommendation\ProductPageResolver;
use Ordo\Automation\Model\Recommendation\ProductRecommender;
use Ordo\Automation\Model\Recommendation\SellableProductFilter;
use PHPUnit\Framework\TestCase;

class ProductRecommenderTest extends TestCase
{
    /** @var list<array{0: string[], 1: int}> what the co-purchase index was asked for */
    private array $indexCalls = [];

    /**
     * @param string[] $ownSkus what the customer's own order lookup returns
     */
    private function makeConnection(array $ownSkus): AdapterInterface
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinInner')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('distinct')->willReturnSelf();

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchCol')->willReturn($ownSkus);

        return $connection;
    }

    /**
     * @param string[] $related what the co-purchase index returns
     * @param string[] $bestSellers the stored best-seller ranking
     * @param string[] $unsellable what can't be bought right now
     */
    private function makeRecommender(
        AdapterInterface $connection,
        array $related = [],
        array $bestSellers = [],
        ?BestSellerRanking $bestSellerRanking = null,
        array $unsellable = []
    ): ProductRecommender {
        $resourceConnection = $this->createStub(ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($connection);
        $resourceConnection->method('getTableName')->willReturnCallback(fn (string $t) => $t);

        if ($bestSellerRanking === null) {
            $bestSellerRanking = $this->createStub(BestSellerRanking::class);
            $bestSellerRanking->method('getRankedSkus')->willReturn($bestSellers);
        }

        $coPurchaseIndex = $this->createStub(CoPurchaseIndex::class);
        $coPurchaseIndex->method('relatedSkus')->willReturnCallback(
            function (array $seedSkus, int $limit) use ($related): array {
                $this->indexCalls[] = [$seedSkus, $limit];

                return $related;
            }
        );

        $sellableProductFilter = $this->createStub(SellableProductFilter::class);
        $sellableProductFilter->method('filter')->willReturnCallback(
            static fn (array $skus): array => array_values(array_diff($skus, $unsellable))
        );

        $productPageResolver = $this->createStub(ProductPageResolver::class);
        $productPageResolver->method('resolve')->willReturnCallback(
            static fn (array $skus): array => $skus === ['SHIRT-RED'] ? ['shirt-red' => ['SHIRT', 'OUTFIT']] : []
        );

        return new ProductRecommender(
            $resourceConnection,
            $bestSellerRanking,
            $coPurchaseIndex,
            $sellableProductFilter,
            $productPageResolver
        );
    }

    public function testCoPurchaseSignalIsReadFromTheIndexForTheCustomersOwnSkus(): void
    {
        $recommender = $this->makeRecommender(
            $this->makeConnection(['SKU-A', 'SKU-Q']),
            ['SKU-B', 'SKU-C', 'SKU-D', 'SKU-E']
        );

        self::assertSame(['SKU-B', 'SKU-C', 'SKU-D', 'SKU-E'], $recommender->getRecommendedSkus(42, 4));
        self::assertSame([[['SKU-A', 'SKU-Q'], 24]], $this->indexCalls);
    }

    public function testBestSellerFallbackFillsGapWhenNoCoPurchaseSignal(): void
    {
        $recommender = $this->makeRecommender($this->makeConnection(['SKU-A']), [], ['SKU-X', 'SKU-Y', 'SKU-Z', 'SKU-W']);

        self::assertSame(['SKU-X', 'SKU-Y', 'SKU-Z', 'SKU-W'], $recommender->getRecommendedSkus(42, 4));
    }

    public function testZeroOrderCustomerGetsPureBestSellerFallbackWithoutAskingTheIndex(): void
    {
        $recommender = $this->makeRecommender($this->makeConnection([]), ['SKU-NEVER'], ['SKU-X', 'SKU-Y', 'SKU-Z', 'SKU-W']);

        self::assertSame(['SKU-X', 'SKU-Y', 'SKU-Z', 'SKU-W'], $recommender->getRecommendedSkus(42, 4));
        self::assertSame([], $this->indexCalls);
    }

    public function testReturnsEmptyArrayWhenLimitIsZeroOrLess(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('select');

        self::assertSame([], $this->makeRecommender($connection)->getRecommendedSkus(42, 0));
    }

    /**
     * customerId<=0 skips the "own purchases" lookup entirely (no such customer to look up) and
     * falls straight through to the stored store-wide best-seller ranking — no order query at
     * all.
     */
    public function testFallsBackToBestSellersWhenCustomerIdIsZeroOrLess(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('fetchCol');

        $recommender = $this->makeRecommender($connection, [], ['SKU-X', 'SKU-Y']);

        self::assertSame(['SKU-X', 'SKU-Y'], $recommender->getRecommendedSkus(0, 4));
    }

    public function testBestSellerPaddingSkipsOwnAndAlreadyRecommendedSkus(): void
    {
        $recommender = $this->makeRecommender(
            $this->makeConnection(['SKU-A']),
            ['SKU-B'],
            ['SKU-A', 'SKU-B', 'SKU-X', 'SKU-Y', 'SKU-Z']
        );

        self::assertSame(['SKU-B', 'SKU-X', 'SKU-Y'], $recommender->getRecommendedSkus(42, 3));
    }

    public function testStoredRankingIsNotReadWhenCoPurchaseFillsTheLimit(): void
    {
        $bestSellerRanking = $this->createMock(BestSellerRanking::class);
        $bestSellerRanking->expects(self::never())->method('getRankedSkus');

        $recommender = $this->makeRecommender($this->makeConnection(['SKU-A']), ['SKU-B', 'SKU-C'], [], $bestSellerRanking);

        self::assertSame(['SKU-B', 'SKU-C'], $recommender->getRecommendedSkus(42, 2));
    }

    public function testProductsThatCannotBeBoughtAreReplacedByTheNextOnes(): void
    {
        $recommender = $this->makeRecommender(
            $this->makeConnection(['SKU-A']),
            ['SKU-OFF', 'SKU-B', 'SKU-C'],
            [],
            null,
            ['SKU-OFF']
        );
        self::assertSame(['SKU-B', 'SKU-C'], $recommender->getRecommendedSkus(42, 2));

        $recommender = $this->makeRecommender(
            $this->makeConnection(['SKU-A']),
            ['SKU-OFF', 'SKU-B'],
            ['SKU-SOLD-OUT', 'SKU-X', 'SKU-Y', 'SKU-Z'],
            null,
            ['SKU-OFF', 'SKU-SOLD-OUT']
        );
        self::assertSame(['SKU-B', 'SKU-X', 'SKU-Y'], $recommender->getRecommendedSkus(42, 3));
    }

    public function testTheProductOfAVariantTheCustomerBoughtIsNotRecommended(): void
    {
        $recommender = $this->makeRecommender(
            $this->makeConnection(['SHIRT-RED']),
            ['SHIRT', 'SKU-B'],
            ['OUTFIT', 'SHIRT-RED', 'SKU-X']
        );

        self::assertSame(['SKU-B', 'SKU-X'], $recommender->getRecommendedSkus(42, 4));
        self::assertSame(['SKU-B'], $recommender->getRecommendedSkus(42, 1));
    }
}
