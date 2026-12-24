<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Model\QuoteFactory;
use Magento\SalesRule\Model\RuleFactory;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * "Cheapest item free" in a shop with prices and discounts including tax: a real cart, tax rate and
 * cart rule. The free unit must cost nothing, its tax included.
 */
class CheapestItemFreeIncludesTaxTest extends TestCase
{
    private const array SETTINGS = [
        'tax/calculation/price_includes_tax' => '1',
        'tax/calculation/discount_tax' => '1',
        'shipping/origin/country_id' => 'PL',
    ];

    private static ObjectManagerInterface $objectManager;

    /** @var list<string> */
    private array $skus = [];

    /** @var array<string, int> table => id of the row this test added */
    private array $rows = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('frontend');
        self::$objectManager->get(\Magento\Framework\Registry::class)->register('isSecureArea', true);
    }

    protected function tearDown(): void
    {
        foreach (array_keys(self::SETTINGS) as $path) {
            self::$objectManager->get(WriterInterface::class)->delete($path);
        }
        self::$objectManager->get(ReinitableConfigInterface::class)->reinit();
        $resource = self::$objectManager->get(ResourceConnection::class);
        foreach (['salesrule' => 'rule_id', 'tax_calculation_rule' => 'tax_calculation_rule_id',
            'tax_calculation_rate' => 'tax_calculation_rate_id'] as $table => $idColumn) {
            if (isset($this->rows[$table])) {
                $resource->getConnection()->delete(
                    $resource->getTableName($table),
                    [$idColumn . ' = ?' => $this->rows[$table]]
                );
            }
        }
        foreach ($this->skus as $sku) {
            self::$objectManager->get(ProductRepositoryInterface::class)->deleteById($sku);
        }
    }

    public function testTheTaxOfTheFreeUnitIsNotCharged(): void
    {
        foreach (self::SETTINGS as $path => $value) {
            self::$objectManager->get(WriterInterface::class)->save($path, $value);
        }
        self::$objectManager->get(ReinitableConfigInterface::class)->reinit();
        $customerTaxClass = $this->addTaxRate();
        $this->addRule();

        $quote = self::$objectManager->get(QuoteFactory::class)->create();
        $quote->setStoreId((int) self::$objectManager->get(StoreManagerInterface::class)->getStore()->getId());
        $quote->setCustomerIsGuest(true)->setCustomerGroupId(0)->setCustomerTaxClassId($customerTaxClass);
        foreach ([123.0, 246.0] as $price) {
            $quote->addProduct($this->createProduct($price), 1);
        }
        foreach ([$quote->getBillingAddress(), $quote->getShippingAddress()] as $address) {
            $address->setCountryId('PL')->setPostcode('00-001');
        }
        $quote->collectTotals();

        $address = $quote->getShippingAddress();
        self::assertEqualsWithDelta(-123.0, (float) $address->getDiscountAmount(), 0.001);
        self::assertEqualsWithDelta(46.0, (float) $address->getTaxAmount(), 0.001);
        self::assertEqualsWithDelta(246.0, (float) $quote->getGrandTotal(), 0.001);
    }

    private function addTaxRate(): int
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $classes = $connection->fetchPairs(
            $connection->select()->from($resource->getTableName('tax_class'), ['class_type', 'class_id'])
        );
        $code = uniqid('ordo-it-');
        $connection->insert($resource->getTableName('tax_calculation_rate'), [
            'tax_country_id' => 'PL', 'tax_region_id' => 0, 'tax_postcode' => '*', 'code' => $code, 'rate' => 23,
        ]);
        $this->rows['tax_calculation_rate'] = (int) $connection->lastInsertId();
        $connection->insert(
            $resource->getTableName('tax_calculation_rule'),
            ['code' => $code, 'priority' => 0, 'position' => 0, 'calculate_subtotal' => 0]
        );
        $this->rows['tax_calculation_rule'] = (int) $connection->lastInsertId();
        // Goes away with the rate and the rule (ON DELETE CASCADE).
        $connection->insert($resource->getTableName('tax_calculation'), [
            'tax_calculation_rate_id' => $this->rows['tax_calculation_rate'],
            'tax_calculation_rule_id' => $this->rows['tax_calculation_rule'],
            'customer_tax_class_id' => $classes['CUSTOMER'],
            'product_tax_class_id' => $classes['PRODUCT'],
        ]);

        return (int) $classes['CUSTOMER'];
    }

    private function addRule(): void
    {
        $rule = self::$objectManager->get(RuleFactory::class)->create();
        $rule->setData([
            'name' => 'Ordo cheapest item free',
            'is_active' => 1,
            'website_ids' => [(int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId()],
            'customer_group_ids' => [0],
            'coupon_type' => 1,
            'simple_action' => 'ordo_cheapest_item_free',
            'discount_amount' => 100,
            'stop_rules_processing' => 1,
            'sort_order' => 0,
        ]);
        $rule->save();
        $this->rows['salesrule'] = (int) $rule->getId();
    }

    private function createProduct(float $price): ProductInterface
    {
        $sku = uniqid('ordo-cheapest-');
        $product = self::$objectManager->get(ProductInterfaceFactory::class)->create();
        $product->setTypeId(Type::TYPE_SIMPLE)
            ->setAttributeSetId(4)
            ->setSku($sku)
            ->setName('Ordo cheapest item ' . $sku)
            ->setPrice($price)
            ->setStatus(Status::STATUS_ENABLED)
            ->setTaxClassId(2)
            ->setWebsiteIds([(int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId()])
            ->setStockData(['use_config_manage_stock' => 1, 'qty' => 100, 'is_in_stock' => 1]);
        $this->skus[] = $sku;

        return self::$objectManager->get(ProductRepositoryInterface::class)->save($product);
    }
}
