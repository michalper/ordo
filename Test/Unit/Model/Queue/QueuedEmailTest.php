<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Queue;

use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\Campaign\Action\SendRetrier;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Ordo\Automation\Model\Queue\QueuedEmailConsumer;
use Ordo\Automation\Model\Queue\QueuedEmailPublisher;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Publisher and consumer together: they only have to agree with each other on the message.
 */
class QueuedEmailTest extends TestCase
{
    private function store(int $id): StoreInterface
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn((string) $id);

        return $store;
    }

    private function queuedMessage(?StoreInterface $store): string
    {
        $message = '';
        $publisher = $this->createMock(PublisherInterface::class);
        $publisher->expects(self::once())->method('publish')->willReturnCallback(
            static function (string $topic, string $body) use (&$message): void {
                self::assertSame('ordo.automation.email', $topic);
                $message = $body;
            }
        );
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($this->store(3));

        (new QueuedEmailPublisher($publisher, new Json(), $storeManager))
            ->publish('tpl', ['customer_name' => 'Jan'], 'jan@example.com', 'Jan', $store);

        return $message;
    }

    public function testQueuedEmailIsSentWithTheSameValuesFromTheCurrentStore(): void
    {
        $store = $this->store(3);
        $sender = $this->createMock(ReminderEmailSender::class);
        $sender->expects(self::once())->method('getStore')->with(3)->willReturn($store);
        $sender->expects(self::once())->method('send')
            ->with('tpl', ['customer_name' => 'Jan'], 'jan@example.com', 'Jan', $store);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        (new QueuedEmailConsumer(new Json(), $sender, new SendRetrier(1), $logger))
            ->execute($this->queuedMessage(null));
    }

    public function testAnExplicitStoreWinsOverTheCurrentOne(): void
    {
        self::assertSame(8, json_decode($this->queuedMessage($this->store(8)), true)['store_id']);
    }

    public function testASendThatKeepsFailingIsTriedThreeTimesThenLogged(): void
    {
        $sender = $this->createMock(ReminderEmailSender::class);
        $sender->method('getStore')->willReturn($this->store(3));
        $sender->expects(self::exactly(3))->method('send')->willThrowException(new \RuntimeException('smtp down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')
            ->with('Ordo_Automation: failed to send a queued email: smtp down');

        (new QueuedEmailConsumer(new Json(), $sender, new SendRetrier(1), $logger))
            ->execute($this->queuedMessage(null));
    }

    public function testAnUnreadableMessageIsLoggedNotThrown(): void
    {
        $sender = $this->createMock(ReminderEmailSender::class);
        $sender->expects(self::never())->method('send');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        (new QueuedEmailConsumer(new Json(), $sender, new SendRetrier(1), $logger))->execute('{broken');
    }
}
