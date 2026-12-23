<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Segment;

use Ordo\Automation\Model\Segment\BulkActionMenu;
use PHPUnit\Framework\TestCase;

class BulkActionMenuTest extends TestCase
{
    public function testGroupsAndLabels(): void
    {
        $menu = new BulkActionMenu();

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
        ], $menu->getGroups());
        self::assertSame('Remove a tag', $menu->getLabel('remove_tag'));
        self::assertNull($menu->getLabel('send_email'));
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

        foreach ((new BulkActionMenu())->getGroups() as $group) {
            foreach ($group['items'] as $item) {
                self::assertContains($item['value'], $registered);
            }
        }
    }
}
