<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ContentBlock;

use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Catalog\Model\ResourceModel\Product\Collection as ProductCollection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\SalesRule\Model\Rule\Condition\Product as ProductCondition;
use Magento\SalesRule\Model\Rule\Condition\Product\Combine;
use Magento\SalesRule\Model\Rule\Condition\Product\Found;
use Magento\SalesRule\Model\Rule\Condition\Product\Subselect;
use Ordo\Automation\Model\ContentBlock\RuleCandidateFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RuleCandidateFilterTest extends TestCase
{
    /** @var list<array{0: mixed, 1: mixed}> */
    private array $attributeFilters = [];

    /** @var list<array{0: mixed, 1: mixed}> */
    private array $categoryConditions = [];

    /**
     * @param array<int, mixed> $conditions
     * @param class-string<Combine> $class
     */
    private function combine(
        array $conditions,
        string $aggregator = 'all',
        string $value = '1',
        string $class = Combine::class
    ): Combine {
        $combine = $this->createStub($class);
        $combine->method('getConditions')->willReturn($conditions);
        $combine->method('getData')->willReturnCallback(static fn (string $key): ?string => match ($key) {
            'aggregator' => $aggregator,
            'value' => $value,
            default => null,
        });

        return $combine;
    }

    private function condition(
        ?string $attribute,
        string $operator,
        mixed $value,
        ?string $scope = null,
        string $input = 'select',
        string $backend = 'int',
        ?int $attributeId = 7
    ): ProductCondition {
        $eavAttribute = $this->createStub(Attribute::class);
        $eavAttribute->method('getId')->willReturn($attributeId);
        $eavAttribute->method('getFrontendInput')->willReturn($input);
        $eavAttribute->method('getBackendType')->willReturn($backend);

        $condition = $this->createStub(ProductCondition::class);
        $condition->method('getAttributeObject')->willReturn($eavAttribute);
        $condition->method('getValueParsed')->willReturn($value);
        $condition->method('getData')->willReturnCallback(static fn (string $key): ?string => match ($key) {
            'attribute' => $attribute,
            'operator' => $operator,
            'attribute_scope' => $scope,
            default => null,
        });

        return $condition;
    }

    private function apply(object $combine): void
    {
        $categorySelect = $this->createStub(Select::class);
        $categorySelect->method('from')->willReturnSelf();
        $categorySelect->method('joinInner')->willReturnSelf();
        $categorySelect->method('where')->willReturnCallback(
            function (mixed $where, mixed $value) use ($categorySelect): Select {
                $this->categoryConditions[] = [$where, $value];

                return $categorySelect;
            }
        );
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($categorySelect);

        $collection = $this->createStub(ProductCollection::class);
        $collection->method('getConnection')->willReturn($connection);
        $collection->method('getTable')->willReturnArgument(0);
        $collection->method('addAttributeToFilter')->willReturnCallback(
            function (mixed $attribute, mixed $filter) use ($collection): ProductCollection {
                $this->attributeFilters[] = [$attribute, $filter];

                return $collection;
            }
        );

        (new RuleCandidateFilter())->apply($collection, $combine);
    }

    public function testExactConditionsBecomeFilters(): void
    {
        $this->apply($this->combine([
            $this->condition('sku', '()', ['A', 'B'], attributeId: null),
            $this->condition('attribute_set_id', '==', '4', attributeId: null),
            $this->condition('color', '==', '12'),
            $this->condition('name', '==', 'Shirt', input: 'text', backend: 'varchar'),
        ]));

        self::assertSame([
            ['sku', ['in' => ['A', 'B']]],
            ['attribute_set_id', ['in' => ['4']]],
            ['color', ['in' => ['12']]],
            ['name', ['in' => ['Shirt']]],
        ], $this->attributeFilters);
    }

    #[DataProvider('categoryOperators')]
    public function testCategoriesIncludeTheirSubcategories(string $operator): void
    {
        $this->apply($this->combine([$this->condition('category_ids', $operator, ['3', '5'])]));

        self::assertSame([['target.entity_id IN (?)', [3, 5]]], $this->categoryConditions);
        self::assertCount(1, $this->attributeFilters);
        self::assertSame('entity_id', $this->attributeFilters[0][0]);
        self::assertIsArray($this->attributeFilters[0][1]);
        self::assertInstanceOf(Select::class, $this->attributeFilters[0][1]['in'] ?? null);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function categoryOperators(): array
    {
        return ['is' => ['=='], 'contains' => ['{}'], 'is one of' => ['()']];
    }

    /**
     * Anything the filter can't express exactly has to stay in, for the rule itself to decide.
     */
    public function testInexactConditionsAreSkippedAndTheNextOneStillApplies(): void
    {
        $this->apply($this->combine([
            $this->condition('category_ids', '!()', ['3']),
            $this->condition('sku', '!=', 'A'),
            $this->condition('sku', '{}', 'A'),
            $this->condition('sku', '==', ''),
            $this->condition('sku', '==', null),
            $this->condition('color', '()', ['12', '0']),
            $this->condition('color', '==', '12', scope: 'children'),
            $this->condition('price', '==', '10', input: 'price', backend: 'decimal'),
            $this->condition('weight', '==', '10', input: 'text', backend: 'decimal'),
            $this->condition('materials', '==', '10', input: 'multiselect', backend: 'varchar'),
            $this->condition('quote_item_qty', '==', '10', input: 'text', attributeId: null),
            'not a condition',
            $this->condition(null, '==', '12'),
            $this->condition('size', '==', '9'),
        ]));

        self::assertSame([['size', ['in' => ['9']]]], $this->attributeFilters);
    }

    public function testAnythingButAConditionGroupIsLeftAlone(): void
    {
        $this->apply(new \stdClass());

        self::assertSame([], $this->attributeFilters);
    }

    public function testAnyOfSeveralAndNegatedGroupsAreSkipped(): void
    {
        $one = $this->condition('color', '==', '1');
        $two = $this->condition('color', '==', '2');

        $this->apply($this->combine([$one, $two], 'any'));
        $this->apply($this->combine([$one], 'all', '0'));

        self::assertSame([], $this->attributeFilters);
    }

    public function testAnyWithOneConditionAndNestedGroupsApply(): void
    {
        $this->apply($this->combine([
            $this->combine([$this->condition('color', '==', '1')], 'any'),
            $this->combine([$this->condition('color', '==', '2')], class: Found::class),
            $this->combine([$this->condition('color', '==', '3')], class: Subselect::class),
            $this->condition('size', '==', '9'),
        ]));

        self::assertSame([['color', ['in' => ['1']]], ['size', ['in' => ['9']]]], $this->attributeFilters);
    }
}
