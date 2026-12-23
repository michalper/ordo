<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\ProductFeed\AiAgentFeedGenerator;
use Ordo\Automation\Model\ProductFeed\CatalogFeedProductFetcher;
use PHPUnit\Framework\TestCase;

/**
 * A product on sale is in the feed with its sale price: the one in Magento's price index, which the
 * store shows. The price is changed in a transaction that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/ProductFeedSalePriceTest.php
 */
class ProductFeedSalePriceTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('crontab');
    }

    public function testTheFeedShowsTheIndexedSalePrice(): void
    {
        $storeId = (int) self::$objectManager->get(StoreManagerInterface::class)->getDefaultStoreView()?->getId();
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $connection->beginTransaction();
        try {
            $product = $this->firstProduct($storeId);
            if ($product === null) {
                self::markTestSkipped('The catalog has no visible product.');
            }
            $connection->update(
                $resource->getTableName('catalog_product_index_price'),
                ['final_price' => 0.37, 'min_price' => 0.37],
                ['entity_id = ?' => $product->getId()]
            );

            $generator = self::$objectManager->create(AiAgentFeedGenerator::class);
            $generator->startFeed($storeId);
            $onSale = $this->firstProduct($storeId);
            self::assertNotNull($onSale);
            $onSale->setData('image', '/o/n/one.jpg');
            $generator->addProduct($onSale);

            self::assertStringContainsString('"price":0.37', $generator->finishFeed()['content']);
        } finally {
            $connection->rollBack();
        }
    }

    private function firstProduct(int $storeId): ?\Magento\Catalog\Model\Product
    {
        foreach (self::$objectManager->create(CatalogFeedProductFetcher::class)->fetchByPage($storeId) as $product) {
            return $product;
        }

        return null;
    }
}
