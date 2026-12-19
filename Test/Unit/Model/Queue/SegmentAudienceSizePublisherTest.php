<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Queue;

use Magento\Framework\MessageQueue\PublisherInterface;
use Ordo\Automation\Model\Queue\SegmentAudienceSizePublisher;
use Ordo\Automation\Model\Segment\AudienceSizeRecountState;
use PHPUnit\Framework\TestCase;

class SegmentAudienceSizePublisherTest extends TestCase
{
    public function testTopicName(): void
    {
        self::assertSame('ordo.automation.segment.audience_size', SegmentAudienceSizePublisher::TOPIC);
    }

    public function testPublishesTheSegmentIdOnlyWhenThisRequestQueuedIt(): void
    {
        $state = $this->createMock(AudienceSizeRecountState::class);
        $state->expects(self::once())->method('requestRecount')->with(7)->willReturn(true);
        $state->expects(self::never())->method('release');

        $publisher = $this->createMock(PublisherInterface::class);
        $publisher->expects(self::once())->method('publish')->with('ordo.automation.segment.audience_size', '7');

        self::assertTrue((new SegmentAudienceSizePublisher($publisher, $state))->request(7));
    }

    public function testDoesNotPublishWhenAlreadyQueuedOrFresh(): void
    {
        $state = $this->createMock(AudienceSizeRecountState::class);
        $state->expects(self::once())->method('requestRecount')->with(7)->willReturn(false);

        $publisher = $this->createMock(PublisherInterface::class);
        $publisher->expects(self::never())->method('publish');

        self::assertFalse((new SegmentAudienceSizePublisher($publisher, $state))->request(7));
    }

    public function testReleasesTheSegmentAndRethrowsWhenPublishingFails(): void
    {
        $state = $this->createMock(AudienceSizeRecountState::class);
        $state->method('requestRecount')->willReturn(true);
        $state->expects(self::once())->method('release')->with(7);

        $publisher = $this->createStub(PublisherInterface::class);
        $publisher->method('publish')->willThrowException(new \RuntimeException('queue down'));

        $this->expectExceptionMessage('queue down');
        (new SegmentAudienceSizePublisher($publisher, $state))->request(7);
    }
}
