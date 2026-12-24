<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Segment;

use PHPUnit\Framework\TestCase;

class BulkActionMenuTest extends TestCase
{
    use MakesBulkActionMenuTrait;

    public function testGroupsAndLabels(): void
    {
        $menu = $this->makeBulkActionMenu();

        self::assertSame([
            ['label' => 'Tags', 'items' => [
                ['value' => 'add_tag', 'label' => 'Add a tag'],
                ['value' => 'remove_tag', 'label' => 'Remove a tag'],
            ]],
            ['label' => 'Points', 'items' => [
                ['value' => 'add_points', 'label' => 'Add score points'],
                ['value' => 'add_loyalty_points', 'label' => 'Give loyalty points'],
            ]],
            ['label' => 'Sales', 'items' => [
                ['value' => 'assign_lead_routing_rule', 'label' => 'Assign a sales rep'],
            ]],
            ['label' => 'Customer account', 'items' => [
                ['value' => 'change_customer_group', 'label' => 'Change the customer group'],
            ]],
        ], $menu->getGroups());
        self::assertSame('Remove a tag', $menu->getLabel('remove_tag'));
        self::assertNull($menu->getLabel('send_email'));
        self::assertSame([1 => 'General', 2 => 'Wholesale'], $menu->getCustomerGroups());
    }

    public function testAnAdminWhoMayNotManageCustomersCannotChangeTheirGroup(): void
    {
        $menu = $this->makeBulkActionMenu(false);

        self::assertSame(['Tags', 'Points', 'Sales'], array_column($menu->getGroups(), 'label'));
        self::assertNull($menu->getLabel('change_customer_group'));
    }

    /**
     * The consumer runs the action from this pool; a name missing there would be dropped with a log line.
     */
    public function testEveryActionIsARegisteredCampaignAction(): void
    {
        $di = simplexml_load_file(dirname(__DIR__, 4) . '/etc/di.xml');
        self::assertNotFalse($di);
        $registered = array_map(
            strval(...),
            $di->xpath('//type[@name="Ordo\Automation\Model\Campaign\ActionPool"]//item/@name') ?: []
        );

        foreach ($this->makeBulkActionMenu()->getGroups() as $group) {
            foreach ($group['items'] as $item) {
                self::assertContains($item['value'], $registered);
            }
        }
    }
}
