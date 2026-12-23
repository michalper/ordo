<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign;

/**
 * Puts types into the groups of a menu (view/adminhtml/web/js/choice-menu.js).
 */
class MenuGroups
{
    /**
     * @param array<string, array<string, string>> $groups group name => (type => label)
     * @param array<string, string> $available type => label of every type to offer; one that is in no
     *   group, e.g. from another module, comes last under this label
     * @return array<int, array{label: string, items: array<int, array{value: string, label: string}>}>
     *   without empty groups
     */
    public function arrange(array $groups, array $available): array
    {
        $menu = [];
        foreach ($groups as $name => $labels) {
            $labels = array_intersect_key($labels, $available);
            $available = array_diff_key($available, $labels);
            $menu[] = ['label' => $name, 'items' => $this->items($labels)];
        }
        $menu[] = ['label' => (string) __('Other'), 'items' => $this->items($available)];

        return array_values(array_filter($menu, static fn (array $group): bool => $group['items'] !== []));
    }

    /**
     * @param array<string, string> $labels
     * @return array<int, array{value: string, label: string}>
     */
    private function items(array $labels): array
    {
        return array_map(
            static fn (string $type, string $label): array => ['value' => $type, 'label' => $label],
            array_keys($labels),
            array_values($labels)
        );
    }
}
