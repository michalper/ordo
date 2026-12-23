<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use Ordo\Automation\Model\Campaign\MenuGroups;
use Ordo\Automation\Model\Campaign\TypeLabels;
use Ordo\Automation\Model\Segment\ConditionMenu;
use Ordo\Automation\Model\Segment\ConditionSentences;
use PHPUnit\Framework\TestCase;

/**
 * The segment form offers every condition type registered in ConditionPool. One without a sentence
 * still works, but reads as a bare label, so a new built-in type has to get one, and a place in the
 * menu, where it would otherwise end up under "Other".
 */
class SegmentFormConditionFieldsTest extends TestCase
{
    public function testEveryConditionTypeHasASentenceWithAPlaceForItsFirstField(): void
    {
        $sentences = new ConditionSentences();
        $missing = array_filter(
            $this->conditionTypes(),
            static fn (string $type): bool => !str_contains($sentences->get($type), '%1')
        );

        self::assertSame([], array_values($missing), 'Add a sentence for these types to ConditionSentences');
    }

    public function testEveryConditionTypeThatWorksInASegmentHasItsPlaceInTheMenu(): void
    {
        $menu = new ConditionMenu(new TypeLabels(), new MenuGroups());
        $types = $this->conditionTypes();
        $groups = $menu->getGroups([...$types, 'my_own_type']);
        $other = array_pop($groups);
        $offered = array_merge(...array_map(
            static fn (array $group): array => array_column($group['items'], 'value'),
            $groups
        ));
        $expected = array_filter($types, static fn (string $type): bool => !$menu->isCampaignOnly($type));
        sort($offered);
        sort($expected);

        self::assertSame($expected, $offered);
        self::assertSame(
            ['label' => 'Other', 'items' => [['value' => 'my_own_type', 'label' => 'My Own Type']]],
            $other
        );
    }

    public function testAnUnknownTypeHasNoSentence(): void
    {
        self::assertSame('', (new ConditionSentences())->get('my_own_type'));
    }

    /**
     * @return string[]
     */
    private function conditionTypes(): array
    {
        $xml = simplexml_load_file(dirname(__DIR__, 3) . '/etc/di.xml');
        self::assertNotFalse($xml);
        $types = array_map('strval', $xml->xpath(
            '//type[@name="Ordo\Automation\Model\Campaign\ConditionPool"]//argument[@name="conditions"]/item/@name'
        ) ?: []);
        self::assertGreaterThan(20, count($types));

        return $types;
    }
}
