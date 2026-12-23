<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\SalesRule\Model\Rule\Condition\Product as ProductCondition;
use Magento\SalesRule\Model\Rule\Condition\Product\Combine;
use Magento\SalesRule\Model\RuleFactory;
use Ordo\Automation\Model\ContentBlock\RuleCandidateFilter;
use PHPUnit\Framework\TestCase;

/**
 * The SQL narrowing of a cart price rule's product conditions against real rule and product
 * classes: it finds the product by SKU, and leaves it in when the condition can't be narrowed.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/RuleBlockFindsProductsAnywhereTest.php
 */
class RuleBlockFindsProductsAnywhereTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    /** @var string[] */
    private array $skus = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
        self::$objectManager->get(Registry::class)->register('isSecureArea', true);
    }

    protected function tearDown(): void
    {
        foreach ($this->skus as $sku) {
            self::$objectManager->get(ProductRepositoryInterface::class)->deleteById($sku);
        }
    }

    public function testOnlyProductsThatCanMatchAreLeft(): void
    {
        $wanted = $this->createProduct();
        $other = $this->createProduct();

        self::assertSame([$wanted], $this->narrow('sku', '==', $wanted, [$wanted, $other]));
        self::assertSame([$wanted], $this->narrow('name', '==', 'Name of ' . $wanted, [$wanted, $other]));
        self::assertSame([$wanted, $other], $this->narrow('sku', '!=', $wanted, [$wanted, $other]));
        self::assertSame([], $this->narrow('category_ids', '==', '2', [$wanted, $other]));
    }

    /**
     * @param string[] $among
     * @return string[]
     */
    private function narrow(string $attribute, string $operator, string $value, array $among): array
    {
        $rule = self::$objectManager->get(RuleFactory::class)->create();
        $rule->setData('actions_serialized', (string) json_encode([
            'type' => Combine::class,
            'aggregator' => 'all',
            'value' => '1',
            'conditions' => [[
                'type' => ProductCondition::class,
                'attribute' => $attribute,
                'operator' => $operator,
                'value' => $value,
            ]],
        ]));
        $combine = $rule->getActions();
        self::assertInstanceOf(Combine::class, $combine);

        $collection = self::$objectManager->get(CollectionFactory::class)->create();
        $collection->addAttributeToFilter('sku', ['in' => $among]);
        self::$objectManager->get(RuleCandidateFilter::class)->apply($collection, $combine);
        $collection->addAttributeToSort('entity_id');

        return array_values(array_map(strval(...), $collection->getColumnValues('sku')));
    }

    private function createProduct(): string
    {
        $sku = uniqid('ordo-rule-', true);
        $product = self::$objectManager->get(ProductInterfaceFactory::class)->create();
        $product->setSku($sku)->setName('Name of ' . $sku)->setAttributeSetId(4)->setPrice(10)
            ->setTypeId(Type::TYPE_SIMPLE)->setStatus(Status::STATUS_ENABLED);
        self::$objectManager->get(ProductRepositoryInterface::class)->save($product);
        $this->skus[] = $sku;

        return $sku;
    }
}
