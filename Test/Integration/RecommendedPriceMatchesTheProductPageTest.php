<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Tax\Model\Config as TaxConfig;
use Ordo\Automation\Model\Recommendation\ProductRecommendationRenderer;
use PHPUnit\Framework\TestCase;

/**
 * A recommended product has the price of its page: the sale price, with tax when the store shows it.
 * The product and the tax rate are created in a transaction that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/RecommendedPriceMatchesTheProductPageTest.php
 */
class RecommendedPriceMatchesTheProductPageTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('crontab');
    }

    public function testShowsTheSalePriceWithTheTaxTheStoreShows(): void
    {
        self::$objectManager->get(StoreManagerInterface::class)->setCurrentStore('default');
        $taxConfig = self::$objectManager->get(TaxConfig::class);
        $scopeConfig = new \ReflectionProperty(TaxConfig::class, '_scopeConfig');
        $shopConfig = $scopeConfig->getValue($taxConfig);
        self::assertInstanceOf(ScopeConfigInterface::class, $shopConfig);
        $connection = self::$objectManager->get(ResourceConnection::class)->getConnection();
        $connection->beginTransaction();
        try {
            $sku = uniqid('ordo-price-');
            $product = self::$objectManager->get(ProductInterfaceFactory::class)->create();
            $product->setSku($sku)->setName('Taxed')->setTypeId('simple')->setAttributeSetId(4)
                ->setPrice(200)->setSpecialPrice(100)->setTaxClassId(2);
            self::$objectManager->get(ProductRepositoryInterface::class)->save($product);
            $this->addTaxRate(25.0, $shopConfig->getValue('tax/defaults/country'));

            // Only the display setting differs from the shop: prices kept without tax, shown with it.
            $settings = [
                TaxConfig::CONFIG_XML_PATH_PRICE_INCLUDES_TAX => 0,
                TaxConfig::CONFIG_XML_PATH_PRICE_DISPLAY_TYPE => TaxConfig::DISPLAY_TYPE_INCLUDING_TAX,
            ];
            $withTax = $this->createStub(ScopeConfigInterface::class);
            $withTax->method('getValue')->willReturnCallback(
                static fn (string $path, mixed ...$scope): mixed => $settings[$path]
                    ?? $shopConfig->getValue($path, ...$scope)
            );
            $withTax->method('isSetFlag')->willReturnCallback(
                static fn (string $path, mixed ...$scope): bool => (bool) ($settings[$path]
                    ?? $shopConfig->getValue($path, ...$scope))
            );
            $scopeConfig->setValue($taxConfig, $withTax);

            $text = self::$objectManager->create(ProductRecommendationRenderer::class)->renderText([$sku]);

            self::assertStringContainsString('125.00', $text);
        } finally {
            $scopeConfig->setValue($taxConfig, $shopConfig);
            $connection->rollBack();
        }
    }

    private function addTaxRate(float $rate, mixed $country): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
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
}
