<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Segment;

use Ordo\Automation\Model\CampaignDispatcher;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;
use Ordo\Automation\Model\Segment\MembershipChangePublisher;
use Ordo\Automation\Model\Segment\SegmentMatcher;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class MembershipChangePublisherTest extends TestCase
{
    /**
     * @param string[] $listenedFor
     * @return array<int, array{0: string, 1: array<int, array<string, mixed>>}> what was published
     */
    private function publish(array $listenedFor, bool $isEnabled, array $changes): array
    {
        $dispatcher = $this->createStub(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willReturnCallback(
            static fn (string $event, array $context): bool => $context === ['segment_id' => 7]
                && in_array($event, $listenedFor, true)
        );
        $matcher = $this->createStub(SegmentMatcher::class);
        $matcher->method('isSegmentEnabled')->willReturn($isEnabled);
        $published = [];
        $publisher = $this->createStub(CampaignDispatchPublisher::class);
        $publisher->method('publishMany')->willReturnCallback(
            static function (string $event, array $contexts) use (&$published): void {
                $published[] = [$event, $contexts];
            }
        );

        (new MembershipChangePublisher($dispatcher, $publisher, $matcher, $this->createStub(LoggerInterface::class)))
            ->publish(7, $changes);

        return $published;
    }

    public function testAnnouncesWhoJoinedAndWhoLeft(): void
    {
        self::assertSame([
            ['segment_joined', [
                ['customer_id' => 1, 'segment_id' => 7],
                ['customer_id' => 2, 'segment_id' => 7],
            ]],
            ['segment_left', [['customer_id' => 3, 'segment_id' => 7]]],
        ], $this->publish(['segment_joined', 'segment_left'], true, ['joined' => [1, 2], 'left' => [3]]));
    }

    public function testStaysSilentWhenNobodyListensNothingChangedOrTheSegmentIsOff(): void
    {
        $changes = ['joined' => [1], 'left' => [3]];

        self::assertSame([], $this->publish([], true, $changes));
        self::assertSame([], $this->publish(['segment_joined', 'segment_left'], false, $changes));
        self::assertSame([], $this->publish(['segment_joined', 'segment_left'], true, ['joined' => [], 'left' => []]));
        self::assertCount(1, $this->publish(['segment_left'], true, $changes));
    }

    public function testAFailureIsLoggedAndDoesNotStopTheCount(): void
    {
        $dispatcher = $this->createStub(CampaignDispatcher::class);
        $dispatcher->method('hasCampaignsForTrigger')->willThrowException(new \RuntimeException('no database'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')
            ->with('Ordo_Automation: campaigns were not told about changes in segment #7: no database');

        (new MembershipChangePublisher(
            $dispatcher,
            $this->createStub(CampaignDispatchPublisher::class),
            $this->createStub(SegmentMatcher::class),
            $logger
        ))->publish(7, ['joined' => [1], 'left' => []]);
    }
}
