<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * The segment form offers every condition type registered in ConditionPool, but shows a type's
 * fields only through a switcher rule written by hand. A type without a rule keeps the fields of
 * the previously chosen type, so its value can't be entered and the segment matches nobody.
 */
class SegmentFormConditionFieldsTest extends TestCase
{
    /** Always there, whatever the type. */
    private const array ALWAYS_VISIBLE = ['type'];

    public function testEveryConditionTypeHasASwitcherRuleShowingAField(): void
    {
        $visibility = $this->visibilityByType();
        $missing = array_filter(
            $this->conditionTypes(),
            static fn (string $type): bool => !in_array(true, $visibility[$type] ?? [], true)
        );

        self::assertSame([], array_values($missing), 'Add a switcher rule for these types to ordo_segment_form.xml');
    }

    public function testEveryRuleSwitchesEveryField(): void
    {
        $fields = array_values(array_diff($this->formFields(), self::ALWAYS_VISIBLE));
        sort($fields);

        foreach ($this->visibilityByType() as $type => $visibility) {
            $switched = array_keys($visibility);
            sort($switched);
            self::assertSame($fields, $switched, 'A field the rule leaves out stays visible from the previous type: ' . $type);
        }
    }

    public function testTypesThatOnlyWorkInACampaignShowTheWarning(): void
    {
        $withWarning = array_keys(array_filter(
            $this->visibilityByType(),
            static fn (array $visibility): bool => $visibility['event_only_warning'] ?? false
        ));
        sort($withWarning);

        self::assertSame(['cart_subtotal_gte', 'order_total_gte', 'refund_total_gte', 'visitor_tag'], $withWarning);
    }

    /**
     * @return string[]
     */
    private function conditionTypes(): array
    {
        $types = array_map('strval', $this->load('/etc/di.xml')->xpath(
            '//type[@name="Ordo\Automation\Model\Campaign\ConditionPool"]//argument[@name="conditions"]/item/@name'
        ) ?: []);
        self::assertGreaterThan(20, count($types));

        return $types;
    }

    /**
     * @return string[]
     */
    private function formFields(): array
    {
        return array_map('strval', $this->form()->xpath('//dynamicRows[@name="conditions"]//field/@name') ?: []);
    }

    /**
     * @return array<string, array<string, bool>> [condition type => [field => shown]]
     */
    private function visibilityByType(): array
    {
        $visibility = [];
        $rules = $this->form()->xpath('//dynamicRows[@name="conditions"]//field[@name="type"]//switcherConfig/rules/rule');
        foreach ($rules ?: [] as $rule) {
            foreach ($rule->actions->action as $action) {
                $field = substr((string) strrchr((string) $action->target, '.'), 1);
                $visibility[(string) $rule->value][$field] = (string) $action->params->param === 'true';
            }
        }

        return $visibility;
    }

    private function form(): \SimpleXMLElement
    {
        return $this->load('/view/adminhtml/ui_component/ordo_segment_form.xml');
    }

    private function load(string $path): \SimpleXMLElement
    {
        $xml = simplexml_load_file(dirname(__DIR__, 3) . $path);
        self::assertNotFalse($xml);

        return $xml;
    }
}
