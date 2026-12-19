<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Queue;

use Magento\Framework\DataObject\IdentityGeneratorInterface;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Ordo\Automation\Model\Queue\SegmentBulkActionPublisher;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

class SegmentBulkActionPublisherTest extends TestCase
{
    public function testPublishForSegmentQueuesOneMessageWithAFreshBatchIdAndNoCustomerIds(): void
    {
        $publisher = $this->createMock(PublisherInterface::class);
        $serializer = $this->createMock(SerializerInterface::class);
        $identityGenerator = $this->createMock(IdentityGeneratorInterface::class);
        $identityGenerator->expects(self::once())->method('generateId')->willReturn('batch-uuid-1');

        $serializer->expects(self::once())
            ->method('serialize')
            ->with([
                'segment_id' => 5,
                'action_type' => 'add_tag',
                'params' => ['tags' => ['vip']],
                'batch_id' => 'batch-uuid-1',
            ])
            ->willReturn('{"encoded":true}');

        $publisher->expects(self::once())
            ->method('publish')
            ->with(SegmentBulkActionPublisher::TOPIC, '{"encoded":true}');

        (new SegmentBulkActionPublisher($publisher, $serializer, $identityGenerator))
            ->publishForSegment(5, 'add_tag', ['tags' => ['vip']]);
    }

    public function testPublishSerializesSegmentActionCustomerIdsAndTheGivenBatchId(): void
    {
        $publisher = $this->createMock(PublisherInterface::class);
        $serializer = $this->createMock(SerializerInterface::class);
        $identityGenerator = $this->createMock(IdentityGeneratorInterface::class);
        $identityGenerator->expects(self::never())->method('generateId');

        $serializer->expects(self::once())
            ->method('serialize')
            ->with([
                'segment_id' => 5,
                'action_type' => 'add_tag',
                'params' => ['tag' => 'vip'],
                'customer_ids' => [1, 2, 3],
                'batch_id' => 'batch-uuid-1',
            ])
            ->willReturn('{"encoded":true}');

        $publisher->expects(self::once())
            ->method('publish')
            ->with(SegmentBulkActionPublisher::TOPIC, '{"encoded":true}');

        (new SegmentBulkActionPublisher($publisher, $serializer, $identityGenerator))
            ->publish(5, 'add_tag', ['tag' => 'vip'], [7 => 1, 8 => 2, 9 => 3], 'batch-uuid-1');
    }

    /**
     * Every chunk of one bulk action shares its batch_id, so the (batch_id, customer_id) claims
     * cover the whole action: a redelivered segment message fans out again, and a customer who
     * lands in a different chunk that time is still recognised as already done.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testPublishSplitsLargeCustomerListsIntoChunksThatShareTheBatchId(): void
    {
        $publisherInterface = $this->createMock(PublisherInterface::class);
        $serializer = $this->createStub(SerializerInterface::class);
        $identityGenerator = $this->createStub(IdentityGeneratorInterface::class);

        $customerIds = range(1, SegmentBulkActionPublisher::CHUNK_SIZE + 1);

        $seen = [];
        $serializer->method('serialize')->willReturnCallback(
            function (array $payload) use (&$seen): string {
                $seen[] = [count($payload['customer_ids']), $payload['batch_id']];
                return 'encoded-' . count($seen);
            }
        );
        $publisherInterface->expects(self::exactly(2))->method('publish')
            ->with(SegmentBulkActionPublisher::TOPIC, self::isString());

        (new SegmentBulkActionPublisher($publisherInterface, $serializer, $identityGenerator))
            ->publish(5, 'add_tag', ['tag' => 'vip'], $customerIds, 'batch-x');

        self::assertSame(500, SegmentBulkActionPublisher::CHUNK_SIZE);
        self::assertSame([[SegmentBulkActionPublisher::CHUNK_SIZE, 'batch-x'], [1, 'batch-x']], $seen);
    }

    public function testPublishWithNoCustomersPublishesNothing(): void
    {
        $publisherInterface = $this->createMock(PublisherInterface::class);
        $publisherInterface->expects(self::never())->method('publish');

        (new SegmentBulkActionPublisher(
            $publisherInterface,
            $this->createStub(SerializerInterface::class),
            $this->createStub(IdentityGeneratorInterface::class)
        ))->publish(5, 'add_tag', [], [], 'batch-x');
    }
}
