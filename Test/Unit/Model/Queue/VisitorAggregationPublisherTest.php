<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Queue;

use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Ordo\Automation\Model\Queue\VisitorAggregationPendingFlag;
use Ordo\Automation\Model\Queue\VisitorAggregationPublisher;
use PHPUnit\Framework\TestCase;

class VisitorAggregationPublisherTest extends TestCase
{
    public function testPublishForCustomerSerializesCustomerIdOntoTheTopic(): void
    {
        $publisher = $this->createMock(PublisherInterface::class);
        $serializer = $this->createMock(SerializerInterface::class);

        $serializer->expects(self::once())->method('serialize')->with(['customer_id' => 42])
            ->willReturn('{"customer_id":42}');
        $publisher->expects(self::once())->method('publish')
            ->with(VisitorAggregationPublisher::TOPIC, '{"customer_id":42}');

        (new VisitorAggregationPublisher($publisher, $serializer, $this->flag('customer:42', true)))
            ->publishForCustomer(42);
    }

    public function testPublishForVisitorSerializesVisitorIdOntoTheTopic(): void
    {
        $publisher = $this->createMock(PublisherInterface::class);
        $serializer = $this->createMock(SerializerInterface::class);

        $serializer->expects(self::once())->method('serialize')->with(['visitor_id' => 'v1'])
            ->willReturn('{"visitor_id":"v1"}');
        $publisher->expects(self::once())->method('publish')
            ->with(VisitorAggregationPublisher::TOPIC, '{"visitor_id":"v1"}');

        (new VisitorAggregationPublisher($publisher, $serializer, $this->flag('visitor:v1', true)))
            ->publishForVisitor('v1');
    }

    public function testNothingIsPublishedForACustomerWhoseCheckIsAlreadyQueued(): void
    {
        $publisher = $this->createMock(PublisherInterface::class);
        $publisher->expects(self::never())->method('publish');

        (new VisitorAggregationPublisher(
            $publisher,
            $this->createStub(SerializerInterface::class),
            $this->flag('customer:42', false)
        ))->publishForCustomer(42);
    }

    public function testNothingIsPublishedForAVisitorWhoseCheckIsAlreadyQueued(): void
    {
        $publisher = $this->createMock(PublisherInterface::class);
        $publisher->expects(self::never())->method('publish');

        (new VisitorAggregationPublisher(
            $publisher,
            $this->createStub(SerializerInterface::class),
            $this->flag('visitor:v1', false)
        ))->publishForVisitor('v1');
    }

    private function flag(string $expectedTarget, bool $claimed): VisitorAggregationPendingFlag
    {
        $flag = $this->createMock(VisitorAggregationPendingFlag::class);
        $flag->expects(self::once())->method('claim')->with($expectedTarget)->willReturn($claimed);

        return $flag;
    }
}
