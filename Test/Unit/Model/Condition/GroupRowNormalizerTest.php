<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Condition;

use Ordo\Automation\Model\Condition\GroupRowNormalizer;
use PHPUnit\Framework\TestCase;

class GroupRowNormalizerTest extends TestCase
{
    public function testLogicDefaultsToAllAndOnlyAcceptsAnyAsTheAlternative(): void
    {
        self::assertSame('all', GroupRowNormalizer::buildGroupConditions([])['logic']);
        self::assertSame('all', GroupRowNormalizer::buildGroupConditions(['group_logic' => 'xor'])['logic']);
        self::assertSame('any', GroupRowNormalizer::buildGroupConditions(['group_logic' => 'any'])['logic']);
    }

    public function testMalformedJsonOrItemsAreDroppedNotSaved(): void
    {
        self::assertSame([], GroupRowNormalizer::buildGroupConditions(['group_conditions_json' => '{oops'])['conditions']);

        $result = GroupRowNormalizer::buildGroupConditions(['group_conditions_json' => json_encode([
            'not-an-array',
            ['params' => ['amount' => '1']],
            ['type' => 42],
            ['type' => 'tag', 'params' => ['tags' => ['vip']]],
        ])]);

        self::assertSame([['type' => 'tag', 'params' => ['tags' => ['vip']]]], $result['conditions']);
    }

    public function testEachListIsCappedAtTheMaximum(): void
    {
        $items = array_fill(0, GroupRowNormalizer::MAX_CONDITIONS_PER_LIST + 3, ['type' => 'tag', 'params' => []]);

        $result = GroupRowNormalizer::buildGroupConditions(['group_conditions_json' => json_encode($items)]);

        self::assertCount(GroupRowNormalizer::MAX_CONDITIONS_PER_LIST, $result['conditions']);
    }

    /**
     * Empty params must encode as the JSON object "{}", not the array "[]" a condition's params
     * never are.
     */
    public function testToParamsJsonEncodesEmptyParamsAsAnObjectAndRecursesIntoNestedGroups(): void
    {
        $json = GroupRowNormalizer::toParamsJson([
            'group_logic' => 'any',
            'group_conditions_json' => json_encode([
                ['type' => 'tag'],
                ['type' => 'group', 'group_logic' => 'all', 'group_conditions_json' => json_encode([
                    ['type' => 'country_in', 'params' => ['countries' => 'PL']],
                ])],
            ]),
        ]);

        self::assertSame(
            '{"logic":"any","conditions":[{"type":"tag","params":{}},{"type":"group","params":'
            . '{"logic":"all","conditions":[{"type":"country_in","params":{"countries":"PL"}}]}}]}',
            $json
        );
    }

    public function testSavedParamsRoundTripBackToTheSameSavedBlob(): void
    {
        $saved = [
            'logic' => 'any',
            'conditions' => [
                ['type' => 'tag', 'params' => ['tags' => ['vip']]],
                ['type' => 'group', 'params' => [
                    'logic' => 'all',
                    'conditions' => [['type' => 'order_total_gte', 'params' => ['amount' => '100']]],
                ]],
            ],
        ];

        $row = GroupRowNormalizer::savedParamsToRow($saved);

        self::assertSame('group', $row['type']);
        self::assertSame('any', $row['group_logic']);
        self::assertSame($saved, json_decode(GroupRowNormalizer::toParamsJson($row), true));
    }

    public function testSavedParamsToRowDropsMalformedItemsAndDefaultsMissingParts(): void
    {
        $row = GroupRowNormalizer::savedParamsToRow([
            'logic' => 'xor',
            'conditions' => ['not-an-array', ['type' => 42], ['type' => 'tag'], ['type' => 'group']],
        ]);

        self::assertSame('all', $row['group_logic']);
        self::assertSame(
            '[{"type":"tag","params":{}},{"type":"group","group_logic":"all","group_conditions_json":"[]"}]',
            $row['group_conditions_json']
        );
        self::assertSame('[]', GroupRowNormalizer::savedParamsToRow(['conditions' => 'nope'])['group_conditions_json']);
    }
}
