<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

/**
 * What the segment page can do for everyone in a segment: campaign actions (ActionPool) that need
 * nothing but a customer. Messages aren't here on purpose: only a campaign waits for the end of quiet
 * hours, and a campaign with the "Segment Blast" trigger sends to a whole segment.
 */
class BulkActionMenu
{
    /**
     * @return array<int, array{label: string, items: array<int, array{value: string, label: string}>}>
     */
    public function getGroups(): array
    {
        return [
            ['label' => (string) __('Tags'), 'items' => [
                ['value' => 'add_tag', 'label' => (string) __('Add a tag')],
                ['value' => 'remove_tag', 'label' => (string) __('Remove a tag')],
            ]],
            ['label' => (string) __('Points'), 'items' => [
                ['value' => 'add_points', 'label' => (string) __('Add score points')],
                ['value' => 'add_loyalty_points', 'label' => (string) __('Give loyalty points')],
            ]],
            ['label' => (string) __('Sales'), 'items' => [
                ['value' => 'assign_lead_routing_rule', 'label' => (string) __('Assign a sales rep')],
            ]],
        ];
    }

    /**
     * @return string|null null for an action that isn't in the menu
     */
    public function getLabel(string $action): ?string
    {
        foreach ($this->getGroups() as $group) {
            foreach ($group['items'] as $item) {
                if ($item['value'] === $action) {
                    return $item['label'];
                }
            }
        }

        return null;
    }
}
