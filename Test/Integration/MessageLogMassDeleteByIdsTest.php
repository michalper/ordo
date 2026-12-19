<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\MassAction\SelectedGridRowsDeleter;
use Ordo\Automation\Model\ResourceModel\MessageLog as MessageLogResource;
use PHPUnit\Framework\TestCase;

/**
 * Real-database coverage of the message log grid's mass delete by id: the selection goes through
 * the real grid component (ordo_messagelog_listing) and its data provider, only the selected rows
 * are deleted, and their opened/clicked events go with them through the foreign key cascade.
 * Creates its own rows and removes whatever is left of them.
 */
class MessageLogMassDeleteByIdsTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ResourceConnection $resourceConnection;

    /** @var int[] */
    private array $ids = [];

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
        self::$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('adminhtml');
    }

    protected function setUp(): void
    {
        $this->resourceConnection = self::$objectManager->get(ResourceConnection::class);
        $connection = $this->resourceConnection->getConnection();
        $marker = 'ordo-mass-delete-test-' . uniqid();
        for ($i = 0; $i < 3; $i++) {
            $connection->insert($this->resourceConnection->getTableName('ordo_message_log'), [
                'channel' => 'email',
                'to_address' => $marker . '-' . $i . '@example.test',
                'status' => 'sent',
            ]);
            $id = (int) $connection->lastInsertId();
            $this->ids[] = $id;
            $connection->insert($this->resourceConnection->getTableName('ordo_message_log_event'), [
                'message_log_id' => $id,
                'event_type' => 'opened',
            ]);
        }
    }

    protected function tearDown(): void
    {
        $this->resourceConnection->getConnection()->delete(
            $this->resourceConnection->getTableName('ordo_message_log'),
            ['entity_id IN (?)' => $this->ids]
        );
    }

    public function testDeletesOnlyTheSelectedRowsAndTheirEvents(): void
    {
        [$first, $second, $kept] = $this->ids;
        self::$objectManager->get(RequestInterface::class)->setParams([
            'namespace' => 'ordo_messagelog_listing',
            'selected' => [(string) $first, (string) $second],
        ]);

        $deleted = self::$objectManager->create(SelectedGridRowsDeleter::class)
            ->delete(self::$objectManager->get(MessageLogResource::class));

        self::assertSame(2, $deleted);
        self::assertSame([$kept], $this->remaining('ordo_message_log', 'entity_id'));
        self::assertSame([$kept], $this->remaining('ordo_message_log_event', 'message_log_id'));
    }

    /**
     * @return int[]
     */
    private function remaining(string $table, string $column): array
    {
        $connection = $this->resourceConnection->getConnection();

        return array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->resourceConnection->getTableName($table), [$column])
                ->where($column . ' IN (?)', $this->ids)
                ->order($column)
        ));
    }
}
