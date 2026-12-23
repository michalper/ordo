<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;
use Ordo\Automation\Model\ProductFeed\AiAgentFeedGenerator;
use Ordo\Automation\Model\ProductFeed\CatalogFeedProductFetcher;
use Ordo\Automation\Model\ProductFeed\StorefrontTax;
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

    public function testTheFeedAddsTheTaxTheStorefrontShows(): void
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
            $this->addTaxRate($connection, $resource, 25.0);
            $connection->update(
                $resource->getTableName('catalog_product_index_price'),
                ['final_price' => 100, 'min_price' => 100, 'tax_class_id' => 2],
                ['entity_id = ?' => $product->getId()]
            );

            // Only the display setting differs from the shop: prices kept without tax, shown with it.
            $taxConfig = $this->createStub(TaxConfig::class);
            $taxConfig->method('getPriceDisplayType')->willReturn(TaxConfig::DISPLAY_TYPE_INCLUDING_TAX);
            $taxConfig->method('needPriceConversion')->willReturn(true);
            $taxConfig->method('priceIncludesTax')->willReturn(false);
            $generator = self::$objectManager->create(AiAgentFeedGenerator::class, [
                'storefrontTax' => self::$objectManager->create(StorefrontTax::class, [
                    'catalogHelper' => self::$objectManager->create(CatalogHelper::class, ['taxConfig' => $taxConfig]),
                    'taxConfig' => $taxConfig,
                ]),
            ]);
            $generator->startFeed($storeId);
            $taxed = $this->firstProduct($storeId);
            self::assertNotNull($taxed);
            $taxed->setData('image', '/o/n/one.jpg');
            $generator->addProduct($taxed);

            self::assertStringContainsString('"price":125', $generator->finishFeed()['content']);
        } finally {
            $connection->rollBack();
        }
    }

    private function addTaxRate(AdapterInterface $connection, ResourceConnection $resource, float $rate): void
    {
        $country = self::$objectManager->get(ScopeConfigInterface::class)->getValue('tax/defaults/country');
        $connection->insert($resource->getTableName('tax_calculation_rate'), [
            'tax_country_id' => $country,
            'tax_region_id' => 0,
            'tax_postcode' => '*',
            'code' => uniqid('ordo-'),
            'rate' => $rate,
        ]);
        $rateId = $connection->lastInsertId();
        $connection->insert($resource->getTableName('tax_calculation_rule'), [
            'code' => uniqid('ordo-'),
            'priority' => 0,
            'position' => 0,
            'calculate_subtotal' => 0,
        ]);
        $connection->insert($resource->getTableName('tax_calculation'), [
            'tax_calculation_rate_id' => $rateId,
            'tax_calculation_rule_id' => $connection->lastInsertId(),
            'customer_tax_class_id' => 3,
            'product_tax_class_id' => 2,
        ]);
    }

    private function firstProduct(int $storeId): ?\Magento\Catalog\Model\Product
    {
        foreach (self::$objectManager->create(CatalogFeedProductFetcher::class)->fetchByPage($storeId) as $product) {
            return $product;
        }

        return null;
    }
}
