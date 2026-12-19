<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Ordo\Automation\Model\Campaign\ActionPool;
use Ordo\Automation\Model\Queue\SegmentBulkActionClaimStore;
use Ordo\Automation\Model\Queue\SegmentBulkActionConsumer;
use Ordo\Automation\Model\Queue\SegmentBulkActionPublisher;
use Ordo\Automation\Model\Segment\SegmentMemberResolver;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Real-DB regression for a segment bulk action message redelivered after a hard worker crash.
 * The consumer used to claim the whole chunk before running any action, so a crash part-way left
 * every customer claimed and the redelivery skipped everyone the crashed attempt never reached.
 *
 * The crash is simulated in-process: the action fails for one customer and the claim store's
 * rollback for it throws, so the exception escapes execute() exactly where a killed worker would
 * stop - claims already written stay, nothing after that point runs. Synthetic customer ids are
 * used (neither ordo_customer_score nor the claim table has a foreign key to customer_entity).
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/SegmentBulkActionCrashRedeliveryTest.php
 */
class SegmentBulkActionCrashRedeliveryTest extends TestCase
{
    private const int FIRST_CUSTOMER_ID = 1900000001;
    private const int CUSTOMER_COUNT = 120;
    private const int CRASH_AT_POSITION = 71;
    private const int POINTS = 15;

    private static ObjectManagerInterface $objectManager;

    private string $batchId;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        self::$objectManager = $bootstrap->getObjectManager();
    }

    protected function setUp(): void
    {
        $this->batchId = 'it-crash-' . bin2hex(random_bytes(8));
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testRedeliveryAfterAHardCrashAppliesTheActionToCustomersTheCrashedRunNeverReached(): void
    {
        $customerIds = range(self::FIRST_CUSTOMER_ID, self::FIRST_CUSTOMER_ID + self::CUSTOMER_COUNT - 1);
        $crashAt = $customerIds[self::CRASH_AT_POSITION - 1];
        $message = self::$objectManager->get(SerializerInterface::class)->serialize([
            'action_type' => SegmentBulkActionConsumer::ACTION_ADD_POINTS,
            'params' => ['points' => self::POINTS],
            'customer_ids' => $customerIds,
            'batch_id' => $this->batchId,
        ]);

        $realAddPoints = self::$objectManager->get(ActionPool::class)->get(SegmentBulkActionConsumer::ACTION_ADD_POINTS);
        $crashingAction = new class ($realAddPoints, $crashAt) implements \Ordo\Automation\Api\Campaign\ActionInterface {
            public function __construct(
                private readonly \Ordo\Automation\Api\Campaign\ActionInterface $inner,
                private readonly int $crashAt
            ) {
            }

            public function execute(array &$context, array $params): void
            {
                if ((int) $context['customer_id'] === $this->crashAt) {
                    throw new \RuntimeException('worker killed');
                }
                $this->inner->execute($context, $params);
            }

            public function getParamFields(): array
            {
                return [];
            }
        };
        $crashingClaimStore = new class (self::$objectManager->get(ResourceConnection::class)) extends SegmentBulkActionClaimStore {
            public function unclaim(string $batchId, int $customerId): void
            {
                throw new \LogicException('simulated hard crash - no chance to roll back the claim');
            }
        };

        $crashedRun = new SegmentBulkActionConsumer(
            new ActionPool([SegmentBulkActionConsumer::ACTION_ADD_POINTS => $crashingAction]),
            self::$objectManager->get(SerializerInterface::class),
            self::$objectManager->get(LoggerInterface::class),
            $crashingClaimStore,
            self::$objectManager->get(SegmentMemberResolver::class),
            self::$objectManager->get(SegmentBulkActionPublisher::class)
        );

        try {
            $crashedRun->execute($message);
            self::fail('sanity check: the simulated crash must escape execute()');
        } catch (\LogicException) {
            // The worker "died" here.
        }

        // The queue redelivers the same message to a fresh, healthy worker.
        self::$objectManager->create(SegmentBulkActionConsumer::class)->execute($message);

        $scores = $this->fetchScores($customerIds);
        $subBatch = SegmentBulkActionConsumer::CLAIM_SUB_BATCH_SIZE;
        $crashedSubBatchEnd = (int) (ceil(self::CRASH_AT_POSITION / $subBatch) * $subBatch);

        foreach ($customerIds as $index => $customerId) {
            $position = $index + 1;
            if ($position < self::CRASH_AT_POSITION) {
                self::assertSame(self::POINTS, $scores[$customerId] ?? 0, "customer at #$position applied once, not twice");
            } elseif ($position <= $crashedSubBatchEnd) {
                // The documented trade-off (docs/adr/0111): the sub-batch in flight at the crash.
                self::assertSame(0, $scores[$customerId] ?? 0, "customer at #$position was in the crashed sub-batch");
            } else {
                self::assertSame(self::POINTS, $scores[$customerId] ?? 0, "customer at #$position must get the action on redelivery");
            }
        }
    }

    /**
     * @param int[] $customerIds
     * @return array<int, int>
     */
    private function fetchScores(array $customerIds): array
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();

        $pairs = $connection->fetchPairs(
            $connection->select()
                ->from($resource->getTableName('ordo_customer_score'), ['customer_id', 'score'])
                ->where('customer_id IN (?)', $customerIds)
        );

        $scores = [];
        foreach ($pairs as $customerId => $score) {
            $scores[(int) $customerId] = (int) $score;
        }

        return $scores;
    }

    private function cleanUp(): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $last = self::FIRST_CUSTOMER_ID + self::CUSTOMER_COUNT - 1;

        $connection->delete(
            $resource->getTableName('ordo_customer_score'),
            ['customer_id BETWEEN ' . self::FIRST_CUSTOMER_ID . ' AND ' . $last]
        );
        $connection->delete(
            $resource->getTableName('ordo_segment_bulk_action_claim'),
            ['batch_id = ?' => $this->batchId]
        );
    }
}
