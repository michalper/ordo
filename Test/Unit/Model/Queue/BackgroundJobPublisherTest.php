<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Queue;

use Magento\Framework\MessageQueue\PublisherInterface;
use Ordo\Automation\Model\BackgroundJob\BackgroundJobState;
use Ordo\Automation\Model\Queue\BackgroundJobPublisher;
use PHPUnit\Framework\TestCase;

class BackgroundJobPublisherTest extends TestCase
{
    public function testTopicName(): void
    {
        self::assertSame('ordo.automation.background_job', BackgroundJobPublisher::TOPIC);
    }

    public function testPublishesTheJobCodeOnlyWhenThisRequestQueuedIt(): void
    {
        $state = $this->createMock(BackgroundJobState::class);
        $state->expects(self::once())->method('requestRun')->with('some_job')->willReturn(true);
        $state->expects(self::never())->method('release');

        $publisher = $this->createMock(PublisherInterface::class);
        $publisher->expects(self::once())->method('publish')->with('ordo.automation.background_job', 'some_job');

        self::assertTrue((new BackgroundJobPublisher($publisher, $state))->request('some_job'));
    }

    public function testDoesNotPublishWhenAlreadyQueuedRunningOrJustFinished(): void
    {
        $state = $this->createMock(BackgroundJobState::class);
        $state->expects(self::once())->method('requestRun')->with('some_job')->willReturn(false);

        $publisher = $this->createMock(PublisherInterface::class);
        $publisher->expects(self::never())->method('publish');

        self::assertFalse((new BackgroundJobPublisher($publisher, $state))->request('some_job'));
    }

    public function testReleasesTheJobAndRethrowsWhenPublishingFails(): void
    {
        $state = $this->createMock(BackgroundJobState::class);
        $state->method('requestRun')->willReturn(true);
        $state->expects(self::once())->method('release')->with('some_job');

        $publisher = $this->createStub(PublisherInterface::class);
        $publisher->method('publish')->willThrowException(new \RuntimeException('queue down'));

        $this->expectExceptionMessage('queue down');
        (new BackgroundJobPublisher($publisher, $state))->request('some_job');
    }
}
