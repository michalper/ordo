<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Catalog\Api\CategoryLinkManagementInterface;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterfaceFactory;
use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\CatalogInventory\Model\Indexer\Stock\Processor;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\ContentBlock\CategoryProductLister;
use Ordo\Automation\Model\Recommendation\BestSellerRanking;
use Ordo\Automation\Model\Recommendation\ProductRecommender;
use PHPUnit\Framework\TestCase;

/**
 * Best sellers that are disabled, sold out or not sold in this website are not recommended. Runs in
 * the storefront area, where Magento puts its own stock filter on every product collection.
 * Everything lives in one transaction that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/RecommendOnlySellableProductsTest.php
 */
class RecommendOnlySellableProductsTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    /** @var array<string, string> */
    private array $skus = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('frontend');
        self::$objectManager->configure(self::$objectManager->get(ConfigLoaderInterface::class)->load('frontend'));
        self::$objectManager->get(Registry::class)->register('isSecureArea', true);
    }

    protected function setUp(): void
    {
        self::$objectManager->get(ResourceConnection::class)->getConnection()->beginTransaction();
        $this->skus = [
            'disabled' => $this->createProduct(status: Status::STATUS_DISABLED),
            'sold out' => $this->createProduct(qty: 0),
            'other website' => $this->createProduct(inWebsite: false),
            'first' => $this->createProduct(),
            'second' => $this->createProduct(),
        ];
    }

    protected function tearDown(): void
    {
        self::$objectManager->get(ResourceConnection::class)->getConnection()->rollBack();
    }

    public function testBestSellersNobodyCanBuyAreSkipped(): void
    {
        $ranking = $this->createStub(BestSellerRanking::class);
        $ranking->method('getRankedSkus')->willReturn(array_values($this->skus));

        self::assertSame(
            [$this->skus['first'], $this->skus['second']],
            self::$objectManager->create(ProductRecommender::class, ['bestSellerRanking' => $ranking])
                ->getRecommendedSkus(0, 4)
        );
    }

    public function testABoughtVariantIsRecommendedAsTheProductItBelongsTo(): void
    {
        $repository = self::$objectManager->get(ProductRepositoryInterface::class);
        $variants = [];
        foreach (['red', 'blue', 'orphan'] as $name) {
            $variants[$name] = $this->createProduct(visibility: Visibility::VISIBILITY_NOT_VISIBLE);
        }
        $resource = self::$objectManager->get(ResourceConnection::class);
        foreach (['disabled', 'first'] as $parent) {
            foreach (['red', 'blue'] as $variant) {
                $resource->getConnection()->insert($resource->getTableName('catalog_product_relation'), [
                    'parent_id' => $repository->get($this->skus[$parent])->getId(),
                    'child_id' => $repository->get($variants[$variant])->getId(),
                ]);
            }
        }
        $ranking = $this->createStub(BestSellerRanking::class);
        $ranking->method('getRankedSkus')->willReturn([...array_values($variants), $this->skus['second']]);

        self::assertSame(
            [$this->skus['first'], $this->skus['second']],
            self::$objectManager->create(ProductRecommender::class, ['bestSellerRanking' => $ranking])
                ->getRecommendedSkus(0, 4)
        );
    }

    public function testACategoryBlockListsTheNewestProductsThatCanBeBought(): void
    {
        $category = self::$objectManager->get(CategoryInterfaceFactory::class)->create();
        $category->setName('Ordo sellable')->setIsActive(true)
            ->setParentId((int) self::$objectManager->get(StoreManagerInterface::class)->getStore('default')->getRootCategoryId());
        $categoryId = (int) self::$objectManager->get(CategoryRepositoryInterface::class)->save($category)->getId();
        foreach ($this->skus as $sku) {
            self::$objectManager->get(CategoryLinkManagementInterface::class)->assignProductToCategories($sku, [$categoryId]);
        }

        $lister = self::$objectManager->create(CategoryProductLister::class);
        self::assertSame([$this->skus['second'], $this->skus['first']], $lister->getSkus($categoryId, 10));
        self::assertSame([$this->skus['second']], $lister->getSkus($categoryId, 1));
    }

    private function createProduct(
        int $status = Status::STATUS_ENABLED,
        int $qty = 5,
        bool $inWebsite = true,
        int $visibility = Visibility::VISIBILITY_BOTH
    ): string {
        $storeManager = self::$objectManager->get(StoreManagerInterface::class);
        $storeManager->setCurrentStore('default');
        $sku = uniqid('ordo-sell-');
        $product = self::$objectManager->get(ProductInterfaceFactory::class)->create();
        $product->setSku($sku)->setName($sku)->setTypeId('simple')->setAttributeSetId(4)->setPrice(10)->setStatus($status);
        $product->setVisibility($visibility);
        $product->setWebsiteIds($inWebsite ? [$storeManager->getWebsite()->getId()] : []);
        $product->setStockData(['use_config_manage_stock' => 1, 'qty' => $qty, 'is_in_stock' => $qty > 0 ? 1 : 0]);
        $productId = (int) self::$objectManager->get(ProductRepositoryInterface::class)->save($product)->getId();
        if (!$inWebsite) {
            $resource = self::$objectManager->get(ResourceConnection::class);
            $resource->getConnection()->delete(
                $resource->getTableName('catalog_product_website'),
                ['product_id = ?' => $productId]
            );
        }
        self::$objectManager->get(Processor::class)->getIndexer()->reindexRow($productId);

        return $sku;
    }
}
