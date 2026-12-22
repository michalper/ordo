<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Ordo\Automation\Model\Queue\QueuedEmailConsumer;
use Ordo\Automation\Model\Queue\QueuedEmailPublisher;
use Ordo\Automation\Test\Integration\Fixture\RecordingReminderEmailSender;
use PHPUnit\Framework\TestCase;

/**
 * A queued email lands on its own real queue (etc/communication.xml, etc/queue_*.xml), and what
 * is stored there is enough for the consumer to send it. Only the mail transport is replaced.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/QueuedEmailWiringTest.php
 */
class QueuedEmailWiringTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private string $address = '';

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('crontab');
    }

    protected function setUp(): void
    {
        $this->address = 'ordo-queued-email-' . uniqid() . '@example.test';
    }

    protected function tearDown(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $resource->getConnection()->delete(
            $resource->getTableName('queue_message'),
            ['body LIKE ?' => '%' . $this->address . '%']
        );
    }

    public function testQueuedEmailReachesItsQueueAndIsSentFromIt(): void
    {
        self::$objectManager->get(QueuedEmailPublisher::class)
            ->publish('ordo_welcome_email', ['customer_name' => 'Ada'], $this->address, 'Ada');

        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $bodies = $connection->fetchCol(
            $connection->select()
                ->from(['m' => $resource->getTableName('queue_message')], 'body')
                ->joinInner(['s' => $resource->getTableName('queue_message_status')], 's.message_id = m.id', [])
                ->joinInner(['q' => $resource->getTableName('queue')], 'q.id = s.queue_id', [])
                ->where('q.name = ?', QueuedEmailPublisher::TOPIC)
                ->where('m.body LIKE ?', '%' . $this->address . '%')
        );
        self::assertCount(1, $bodies);

        $sender = self::$objectManager->create(RecordingReminderEmailSender::class);
        // The DB queue stores the publisher's payload JSON-encoded once more.
        self::$objectManager->create(QueuedEmailConsumer::class, ['reminderEmailSender' => $sender])
            ->execute((string) self::$objectManager->get(SerializerInterface::class)->unserialize($bodies[0]));

        self::assertSame(
            [$this->address => ['template' => 'ordo_welcome_email', 'vars' => ['customer_name' => 'Ada']]],
            $sender->sent
        );
    }
}
