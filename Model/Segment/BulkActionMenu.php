<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Segment;

use Magento\Customer\Model\Customer\Attribute\Source\GroupSourceLoggedInOnlyInterface;
use Magento\Framework\AuthorizationInterface;
use Ordo\Automation\Model\Campaign\OptionSourceFlattener;

/**
 * What the segment page can do for everyone in a segment: campaign actions (ActionPool) that need
 * nothing but a customer. Messages aren't here on purpose: only a campaign waits for the end of quiet
 * hours, and a campaign with the "Segment Blast" trigger sends to a whole segment.
 */
class BulkActionMenu
{
    /** What Magento asks for before its own "Assign a Customer Group". */
    private const string CHANGE_GROUP_RESOURCE = 'Magento_Customer::manage';

    public function __construct(
        private readonly AuthorizationInterface $authorization,
        private readonly GroupSourceLoggedInOnlyInterface $groupOptions
    ) {
    }

    /**
     * @return array<int, array{label: string, items: array<int, array{value: string, label: string}>}>
     */
    public function getGroups(): array
    {
        $groups = [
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
        if ($this->authorization->isAllowed(self::CHANGE_GROUP_RESOURCE)) {
            $groups[] = ['label' => (string) __('Customer account'), 'items' => [
                ['value' => 'change_customer_group', 'label' => (string) __('Change the customer group')],
            ]];
        }

        return $groups;
    }

    /**
     * @return array<int|string, string> group id => name, without the group for guests
     */
    public function getCustomerGroups(): array
    {
        return OptionSourceFlattener::toMap($this->groupOptions);
    }

    /**
     * @return string|null null for an action that isn't in the menu of this admin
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
