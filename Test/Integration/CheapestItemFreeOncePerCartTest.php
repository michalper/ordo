<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Catalog\Api\Data\ProductCustomOptionInterfaceFactory;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\DataObject;
use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Model\QuoteFactory;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\RuleFactory;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * "Cheapest item free" with one product on two lines, each with its own engraving: a real cart and
 * cart rule. One unit is free, not one on every line.
 */
class CheapestItemFreeOncePerCartTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ?ProductInterface $product = null;

    private ?Rule $rule = null;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('frontend');
        self::$objectManager->get(\Magento\Framework\Registry::class)->register('isSecureArea', true);
    }

    protected function tearDown(): void
    {
        $this->rule?->delete();
        if ($this->product !== null) {
            self::$objectManager->get(ProductRepositoryInterface::class)->deleteById($this->product->getSku());
        }
    }

    public function testOnlyOneLineGetsAFreeUnit(): void
    {
        $this->rule = $this->createRule();
        $this->product = $this->createProductWithEngraving();
        $optionId = $this->product->getOptions()[0]->getOptionId();

        $quote = self::$objectManager->get(QuoteFactory::class)->create();
        $quote->setStoreId((int) self::$objectManager->get(StoreManagerInterface::class)->getStore()->getId());
        $quote->setCustomerIsGuest(true)->setCustomerGroupId(0);
        foreach (['Anna', 'Jan'] as $text) {
            // A fresh object each time, as each click on "Add to Cart" has.
            $product = self::$objectManager->get(ProductRepositoryInterface::class)
                ->get($this->product->getSku(), false, null, true);
            $quote->addProduct($product, new DataObject(['qty' => 1, 'options' => [$optionId => $text]]));
        }
        foreach ([$quote->getBillingAddress(), $quote->getShippingAddress()] as $address) {
            $address->setCountryId('US');
        }
        $quote->collectTotals();

        self::assertCount(2, $quote->getAllVisibleItems());
        self::assertEqualsWithDelta(-50.0, (float) $quote->getShippingAddress()->getDiscountAmount(), 0.001);
        self::assertEqualsWithDelta(50.0, (float) $quote->getSubtotalWithDiscount(), 0.001);
    }

    private function createRule(): Rule
    {
        $rule = self::$objectManager->get(RuleFactory::class)->create();
        $rule->setData([
            'name' => 'Ordo cheapest item free once',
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

        return $rule;
    }

    private function createProductWithEngraving(): ProductInterface
    {
        $sku = uniqid('ordo-mug-');
        $repository = self::$objectManager->get(ProductRepositoryInterface::class);
        $product = self::$objectManager->get(ProductInterfaceFactory::class)->create();
        $product->setTypeId(Type::TYPE_SIMPLE)
            ->setAttributeSetId(4)
            ->setSku($sku)
            ->setName('Ordo mug ' . $sku)
            ->setPrice(50.0)
            ->setStatus(Status::STATUS_ENABLED)
            ->setTaxClassId(0)
            ->setWebsiteIds([(int) self::$objectManager->get(StoreManagerInterface::class)->getWebsite()->getId()])
            ->setStockData(['use_config_manage_stock' => 1, 'qty' => 100, 'is_in_stock' => 1]);
        $option = self::$objectManager->get(ProductCustomOptionInterfaceFactory::class)->create();
        $option->setProductSku($sku)
            ->setTitle('Engraving')
            ->setType('field')
            ->setIsRequire(true)
            ->setSortOrder(1)
            ->setPrice(0)
            ->setPriceType('fixed');
        $product->setOptions([$option])->setCanSaveCustomOptions(true)->setHasOptions(true);
        $repository->save($product);

        return $repository->get($sku, false, null, true);
    }
}
