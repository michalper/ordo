<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Segment;

use Magento\Directory\Model\Config\Source\Country;
use Ordo\Automation\Api\Campaign\ConditionInterface;
use Ordo\Automation\Model\Campaign\ConditionPool;
use Ordo\Automation\Model\Campaign\MenuGroups;
use Ordo\Automation\Model\Campaign\TypeLabels;
use Ordo\Automation\Model\Config\Source\Category;
use Ordo\Automation\Model\Segment\ConditionFormConfig;
use Ordo\Automation\Model\Segment\ConditionMenu;
use Ordo\Automation\Model\Segment\ConditionSentences;
use PHPUnit\Framework\TestCase;

class ConditionFormConfigTest extends TestCase
{
    /**
     * @param array<string, array<int, array<string, mixed>>> $fieldsByType
     */
    private function makeConfig(array $fieldsByType): ConditionFormConfig
    {
        $conditions = array_map(function (array $fields): ConditionInterface {
            $condition = $this->createStub(ConditionInterface::class);
            $condition->method('getParamFields')->willReturn($fields);

            return $condition;
        }, $fieldsByType);

        $countries = $this->createStub(Country::class);
        // true = a multiselect: no "please select" row in front.
        $countries->method('toOptionArray')->willReturnMap([
            [true, '', [['value' => 'PL', 'label' => 'Poland'], ['value' => 'DE', 'label' => 'Germany']]],
        ]);
        $categories = $this->createStub(Category::class);
        $categories->method('toOptionArray')->willReturn([
            ['value' => 12, 'label' => __('Shoes')],
            ['value' => ['nested'], 'label' => 'A group header is not a choice'],
            'not an option',
            ['value' => 13],
            ['value' => 14, 'label' => ['odd']],
        ]);

        return new ConditionFormConfig(
            new ConditionPool($conditions),
            new TypeLabels(),
            new ConditionSentences(),
            new ConditionMenu(new TypeLabels(), new MenuGroups()),
            $countries,
            $categories
        );
    }

    public function testDescribesEachTypeWithItsSentenceAndFields(): void
    {
        $config = $this->makeConfig([
            'event_occurred' => [
                ['name' => 'event_type', 'label' => 'Event', 'options' => ['cart_add' => 'Added to Cart', 5 => 'Five']],
                ['name' => 'event_key', 'label' => 'SKU (optional)'],
                ['name' => 'within_days', 'label' => 'Within days'],
            ],
            'my_own_type' => [['name' => 'note']],
        ])->get();

        self::assertSame([
            [
                'type' => 'event_occurred',
                'label' => 'Event Occurred (cart/wishlist add)',
                'sentence' => '%1 in the last %3 days, product: %2',
                'campaignOnly' => false,
                'fields' => [
                    [
                        'name' => 'event_type',
                        'label' => 'Event',
                        'optional' => false,
                        'kind' => 'select',
                        'options' => [
                            ['value' => 'cart_add', 'label' => 'Added to Cart'],
                            ['value' => '5', 'label' => 'Five'],
                        ],
                    ],
                    ['name' => 'event_key', 'label' => 'SKU (optional)', 'optional' => true, 'kind' => 'sku'],
                    ['name' => 'within_days', 'label' => 'Within days', 'optional' => false, 'kind' => 'number'],
                ],
            ],
            [
                'type' => 'my_own_type',
                'label' => 'My Own Type',
                'sentence' => '',
                'campaignOnly' => false,
                'fields' => [['name' => 'note', 'label' => 'note', 'optional' => false, 'kind' => 'text']],
            ],
        ], $config['types']);
        self::assertSame([
            ['label' => 'Activity', 'items' => [['value' => 'event_occurred', 'label' => 'Activity in the shop']]],
            ['label' => 'Other', 'items' => [['value' => 'my_own_type', 'label' => 'My Own Type']]],
        ], $config['menu']);
        self::assertSame(10, $config['maxConditions']);
    }

    public function testTagsCountriesAndCategoriesGetTheirOwnControls(): void
    {
        $config = $this->makeConfig([
            'tag' => [
                ['name' => 'tags', 'label' => 'Tags', 'type' => 'tag_multiselect'],
                ['name' => 'match_mode', 'label' => 'Match', 'options' => ['any' => 'Any']],
            ],
            'country_in' => [['name' => 'countries', 'label' => 'Countries']],
            'purchased_category' => [['name' => 'category_id', 'label' => 'Category ID']],
            'purchased_sku' => [['name' => 'sku', 'label' => 'SKU']],
        ])->get();
        $first = array_map(static fn (array $type): array => $type['fields'][0], $config['types']);

        self::assertSame([
            ['name' => 'tags', 'label' => 'Tags', 'optional' => false, 'kind' => 'tags'],
            [
                'name' => 'countries',
                'label' => 'Countries',
                'optional' => false,
                'kind' => 'list',
                'options' => [['value' => 'PL', 'label' => 'Poland'], ['value' => 'DE', 'label' => 'Germany']],
            ],
            [
                'name' => 'category_id',
                'label' => 'Category ID',
                'optional' => false,
                'kind' => 'select',
                'options' => [
                    ['value' => '12', 'label' => 'Shoes'],
                    ['value' => '13', 'label' => ''],
                    ['value' => '14', 'label' => ''],
                ],
            ],
            ['name' => 'sku', 'label' => 'SKU', 'optional' => false, 'kind' => 'sku'],
        ], $first);
        self::assertSame('match_mode', $config['types'][0]['fields'][1]['name']);
    }

    public function testEveryValueThatIsANumberGetsANumberField(): void
    {
        $names = [
            'amount', 'threshold', 'days', 'count', 'percentile', 'ratio_at_least', 'churn_risk_ratio_at_least',
            'within_days', 'engagement_within_days',
        ];
        $config = $this->makeConfig([
            'numbers' => array_map(static fn (string $name): array => ['name' => $name], $names),
        ])->get();

        self::assertSame(
            array_fill_keys($names, 'number'),
            array_column($config['types'][0]['fields'], 'kind', 'name')
        );
    }

    public function testMarksTheTypesThatOnlyWorkInACampaign(): void
    {
        $config = $this->makeConfig([
            'order_total_gte' => [],
            'order_placed_by' => [],
            'cart_subtotal_gte' => [],
            'refund_total_gte' => [],
            'visitor_tag' => [],
            'tag' => [],
        ])->get();

        self::assertSame([
            'order_total_gte' => true,
            'order_placed_by' => true,
            'cart_subtotal_gte' => true,
            'refund_total_gte' => true,
            'visitor_tag' => true,
            'tag' => false,
        ], array_column($config['types'], 'campaignOnly', 'type'));
    }

    public function testPassesEveryTextTheEditorShows(): void
    {
        $script = (string) file_get_contents(
            dirname(__DIR__, 4) . '/view/adminhtml/web/js/segment-condition-builder.js'
        );
        preg_match_all('/\btexts\.(\w+)/', $script, $used);
        $expected = array_values(array_unique($used[1]));
        $texts = $this->makeConfig([])->get()['texts'];
        $passed = array_keys($texts);
        sort($expected);
        sort($passed);

        self::assertNotEmpty($expected);
        self::assertSame($expected, $passed);
        self::assertContainsOnlyString($texts);
        self::assertNotContains('', $texts);
    }
}
