<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Customer\Model\CustomerFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Model\AbstractModel;
use Magento\Framework\ObjectManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Shipment;
use Ordo\Automation\Model\Queue\CampaignDispatchPublisher;
use PHPUnit\Framework\TestCase;

/**
 * An order, shipment or credit memo saved again must not run its campaigns again, whether the
 * object that created it is saved a second time (Magento does that when an admin edits an order)
 * or the record is loaded first. Real saves and the real database queue, rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/OrderTriggersFireOncePerOrderTest.php
 */
class OrderTriggersFireOncePerOrderTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ResourceConnection $resource;
    private AdapterInterface $connection;
    private int $lastMessageId;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('adminhtml');
    }

    protected function setUp(): void
    {
        $this->resource = self::$objectManager->get(ResourceConnection::class);
        $this->connection = $this->resource->getConnection();
        $this->connection->beginTransaction();
        $this->lastMessageId = (int) $this->connection->fetchOne(
            $this->connection->select()->from($this->resource->getTableName('queue_message'), ['MAX(id)'])
        );
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testEachTriggerIsQueuedOnceHoweverOftenTheRecordIsSaved(): void
    {
        $order = $this->createOrder();
        $this->saveTwiceMore($order);
        self::assertSame(1, $this->queued('order_placed', $order), 'order');

        $shipment = self::$objectManager->create(Shipment::class);
        $shipment->setOrder($order)->setStoreId($order->getStoreId())
            ->addItem(self::$objectManager->create(Shipment\Item::class)->setQty(1)->setName('Test'));
        $this->saveTwiceMore($shipment);
        self::assertSame(1, $this->queued('order_shipped', $order), 'shipment');

        $creditmemo = self::$objectManager->create(Creditmemo::class);
        $creditmemo->setOrder($order)->setStoreId($order->getStoreId())->setBaseGrandTotal(5);
        $this->saveTwiceMore($creditmemo);
        self::assertSame(1, $this->queued('order_refunded', $order), 'credit memo');
    }

    /**
     * Creates the record, saves the same object again with a change, then a freshly loaded one.
     */
    private function saveTwiceMore(AbstractModel $entity): void
    {
        $entity->save();
        $entity->setData('customer_note', 'second save')->save();
        $loaded = self::$objectManager->create($entity::class)->load($entity->getId());
        $loaded->setData('customer_note', 'third save')->save();
    }

    private function createOrder(): Order
    {
        $customer = self::$objectManager->get(CustomerFactory::class)->create();
        $customer->setEmail(uniqid('order-once-', true) . '@example.com')->setFirstname('Order')->setLastname('Once')
            ->setWebsiteId(1)->save();

        $order = self::$objectManager->create(Order::class);
        $order->setIncrementId('ONCE' . random_int(100000, 999999))
            ->setStoreId(1)
            ->setCustomerId((int) $customer->getId())
            ->setBaseGrandTotal(10);
        // Not chained: setPayment() returns the payment.
        $order->setPayment(self::$objectManager->create(Payment::class)->setMethod('checkmo'));

        return $order;
    }

    private function queued(string $trigger, Order $order): int
    {
        $bodies = $this->connection->fetchCol(
            $this->connection->select()
                ->from($this->resource->getTableName('queue_message'), ['body'])
                ->where('id > ?', $this->lastMessageId)
                ->where('topic_name = ?', CampaignDispatchPublisher::TOPIC)
        );

        return count(array_filter($bodies, static function (string $body) use ($trigger, $order): bool {
            $message = json_decode((string) json_decode($body, true), true);

            return is_array($message)
                && $message['trigger_event'] === $trigger
                && (int) $message['context']['order_id'] === (int) $order->getId();
        }));
    }
}
