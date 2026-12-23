<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManagerInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item;
use Magento\Sales\Model\Order\Payment;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\OrderApprovalManagement;
use Ordo\Automation\Setup\Patch\Data\AddPendingApprovalOrderStatus;
use PHPUnit\Framework\TestCase;

/**
 * Deciding on a held order that was already paid at checkout. Everything lives in one transaction
 * that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/OrderApprovalOfPaidOrderTest.php
 */
class OrderApprovalOfPaidOrderTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;

    private ResourceConnection $resource;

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
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testRejectingAPaidOrderIsRefusedAndTheDecisionStaysOpen(): void
    {
        $orderId = $this->createHeldOrder(true);
        $token = $this->createApproval($orderId);

        try {
            $this->management()->rejectByToken($token);
            self::fail('A paid order cannot be rejected.');
        } catch (LocalizedException $e) {
            self::assertStringContainsString('already paid', $e->getMessage());
        }

        self::assertSame('pending', $this->approvalStatus($orderId));
        self::assertSame(
            [Order::STATE_PROCESSING, AddPendingApprovalOrderStatus::STATUS_PENDING_APPROVAL],
            $this->orderState($orderId)
        );

        $this->management()->approveByToken($token);
        self::assertSame('approved', $this->approvalStatus($orderId));
        self::assertSame([Order::STATE_PROCESSING, 'processing'], $this->orderState($orderId));
    }

    public function testAnUnpaidOrderIsStillRejectedAndCanceled(): void
    {
        $orderId = $this->createHeldOrder(false);

        $this->management()->rejectByToken($this->createApproval($orderId));

        self::assertSame('rejected', $this->approvalStatus($orderId));
        self::assertSame([Order::STATE_CANCELED, 'canceled'], $this->orderState($orderId));
    }

    private function management(): OrderApprovalManagement
    {
        return self::$objectManager->create(OrderApprovalManagement::class);
    }

    private function createHeldOrder(bool $paid): int
    {
        $store = self::$objectManager->get(StoreManagerInterface::class)->getDefaultStoreView();
        self::assertNotNull($store);

        $item = self::$objectManager->create(Item::class);
        $item->setData([
            'store_id' => (int) $store->getId(),
            'product_id' => $this->createProduct(),
            'product_type' => 'simple',
            'sku' => 'ordo-approval',
            'name' => 'Approval test',
            'qty_ordered' => 1,
            'qty_invoiced' => $paid ? 1 : 0,
        ]);
        $order = self::$objectManager->create(Order::class);
        $order->setData([
            'store_id' => (int) $store->getId(),
            'increment_id' => uniqid('ordo-'),
            'customer_is_guest' => 1,
            'customer_email' => 'approval@example.com',
            'grand_total' => 100,
            'base_grand_total' => 100,
            'total_paid' => $paid ? 100 : 0,
            'base_total_paid' => $paid ? 100 : 0,
        ]);
        $order->setState($paid ? Order::STATE_PROCESSING : Order::STATE_NEW);
        $order->setStatus(AddPendingApprovalOrderStatus::STATUS_PENDING_APPROVAL);
        $order->setPayment(self::$objectManager->create(Payment::class)->setMethod('checkmo'));
        $order->addItem($item);
        self::$objectManager->get(OrderRepositoryInterface::class)->save($order);

        return (int) $order->getEntityId();
    }

    private function createProduct(): int
    {
        $product = self::$objectManager->get(ProductInterfaceFactory::class)->create();
        $product->setTypeId('simple')
            ->setAttributeSetId(4)
            ->setSku(uniqid('ordo-approval-'))
            ->setName('Approval test')
            ->setPrice(100);
        $product->setStockData(['use_config_manage_stock' => 1, 'qty' => 10, 'is_in_stock' => 1]);

        return (int) self::$objectManager->get(ProductRepositoryInterface::class)->save($product)->getId();
    }

    private function createApproval(int $orderId): string
    {
        $token = bin2hex(random_bytes(16));
        $this->connection->insert($this->resource->getTableName('ordo_order_approval'), [
            'order_id' => $orderId,
            'admin_email' => 'boss@example.com',
            'token' => $token,
            'status' => 'pending',
        ]);

        return $token;
    }

    private function approvalStatus(int $orderId): string
    {
        return (string) $this->connection->fetchOne(
            $this->connection->select()
                ->from($this->resource->getTableName('ordo_order_approval'), 'status')
                ->where('order_id = ?', $orderId)
        );
    }

    /**
     * @return array{string, string}
     */
    private function orderState(int $orderId): array
    {
        $row = $this->connection->fetchRow(
            $this->connection->select()
                ->from($this->resource->getTableName('sales_order'), ['state', 'status'])
                ->where('entity_id = ?', $orderId)
        );

        return [(string) $row['state'], (string) $row['status']];
    }
}
