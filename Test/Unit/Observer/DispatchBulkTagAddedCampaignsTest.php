<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer as EventObserver;
use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;
use Ordo\Automation\Observer\DispatchBulkTagAddedCampaigns;
use PHPUnit\Framework\TestCase;

class DispatchBulkTagAddedCampaignsTest extends TestCase
{
    public function testPublishesOneTagAddedContextPerValidCustomer(): void
    {
        $publisher = $this->createMock(CampaignDispatchPublisher::class);
        $publisher->expects(self::once())->method('publishMany')->with('tag_added', [
            ['customer_id' => 4, 'tag' => 'vip'],
            ['customer_id' => 9, 'tag' => 'vip'],
        ]);
        $publisher->expects(self::never())->method('publish');

        (new DispatchBulkTagAddedCampaigns($publisher, $this->dispatcherWithListeners(true)))
            ->execute($this->makeObserver(['4', 0, 9], 'vip'));
    }

    public function testDoesNothingWhenNoCampaignListensForTagAdded(): void
    {
        $publisher = $this->createMock(CampaignDispatchPublisher::class);
        $publisher->expects(self::never())->method('publishMany');

        (new DispatchBulkTagAddedCampaigns($publisher, $this->dispatcherWithListeners(false)))
            ->execute($this->makeObserver([4, 9], 'vip'));
    }

    public function testDoesNothingWithoutATag(): void
    {
        $publisher = $this->createMock(CampaignDispatchPublisher::class);
        $publisher->expects(self::never())->method('publishMany');

        (new DispatchBulkTagAddedCampaigns($publisher, $this->dispatcherWithListeners(true)))
            ->execute($this->makeObserver([4, 9], ''));
    }

    public function testDoesNotEvenCheckForListenersWithoutCustomers(): void
    {
        $publisher = $this->createMock(CampaignDispatchPublisher::class);
        $publisher->expects(self::never())->method('publishMany');
        $dispatcher = $this->createMock(CampaignDispatcher::class);
        $dispatcher->expects(self::never())->method('hasCampaignsForTrigger');

        (new DispatchBulkTagAddedCampaigns($publisher, $dispatcher))->execute($this->makeObserver([], 'vip'));
    }

    /**
     * @param array<int, int|string> $customerIds
     */
    private function makeObserver(array $customerIds, string $tag): EventObserver
    {
        $event = $this->createStub(Event::class);
        $event->method('getData')->willReturnMap([
            ['customer_ids', null, $customerIds],
            ['tag', null, $tag],
        ]);

        $observer = $this->createStub(EventObserver::class);
        $observer->method('getEvent')->willReturn($event);

        return $observer;
    }

    private function dispatcherWithListeners(bool $hasListeners): CampaignDispatcher
    {
        $dispatcher = $this->createStub(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturnCallback(
            static fn (string $trigger): bool => $trigger === 'tag_added' && $hasListeners
        );

        return $dispatcher;
    }
}
