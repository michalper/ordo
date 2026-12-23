<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Campaign\Action\AddPoints;
use Ordo\Automation\Model\ScoreThresholdNotifier;
use PHPUnit\Framework\TestCase;

/**
 * Points added by a campaign start the "score threshold crossed" campaigns, once per crossing. The
 * queued messages and the score live in one transaction that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/ScoreThresholdFromAddedPointsTest.php
 */
class ScoreThresholdFromAddedPointsTest extends TestCase
{
    private const int CUSTOMER_ID = 4000000001;

    private static ObjectManagerInterface $objectManager;

    private AdapterInterface $connection;

    private ResourceConnection $resource;

    private AddPoints $addPoints;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
        self::$objectManager->get(State::class)->setAreaCode('crontab');
    }

    protected function setUp(): void
    {
        $this->resource = self::$objectManager->get(ResourceConnection::class);
        $this->connection = $this->resource->getConnection();
        $this->connection->beginTransaction();

        $config = $this->createStub(Config::class);
        $config->method('isLeadScoringEnabled')->willReturn(true);
        $config->method('getScoreThreshold')->willReturn(50);
        $this->addPoints = self::$objectManager->create(AddPoints::class, [
            'scoreThresholdNotifier' => self::$objectManager->create(ScoreThresholdNotifier::class, [
                'config' => $config,
            ]),
        ]);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
    }

    public function testEveryCrossingQueuesTheTriggerOnceAndAThresholdCampaignCannotRestartItself(): void
    {
        $context = ['customer_id' => self::CUSTOMER_ID];

        $this->add($context, 40);
        self::assertCount(0, $this->queuedContexts());

        $this->add($context, 10);
        $this->add($context, 30);
        self::assertCount(1, $this->queuedContexts(), 'one message when 50 is reached, none for the points after it');

        // The campaign started by that message takes all points away and gives them back.
        $threshold = $this->queuedContexts()[0];
        $this->add($threshold, -80);
        $this->add($threshold, 80);
        self::assertCount(1, $this->queuedContexts(), 'the threshold campaign must not start itself');

        $this->add($context, -60);
        $this->add($context, 60);
        self::assertCount(2, $this->queuedContexts(), 'falling below and reaching it again is a new crossing');
    }

    /**
     * @param array<string, mixed> $context
     */
    private function add(array $context, int $points): void
    {
        $this->addPoints->execute($context, ['points' => (string) $points]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function queuedContexts(): array
    {
        $bodies = $this->connection->fetchCol(
            $this->connection->select()
                ->from($this->resource->getTableName('queue_message'), 'body')
                ->where('body LIKE ?', '%score_threshold_crossed%' . self::CUSTOMER_ID . '%')
        );

        return array_map(static function (string $body): array {
            $message = json_decode($body, true);

            return (is_string($message) ? json_decode($message, true) : $message)['context'];
        }, $bodies);
    }
}
