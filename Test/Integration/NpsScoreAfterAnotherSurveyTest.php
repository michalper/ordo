<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Model\Campaign\ConditionPool;
use PHPUnit\Framework\TestCase;

/**
 * The NPS conditions use a customer's latest NPS answer, also after the customer answered a survey
 * of another kind - for one customer and for a whole segment. Everything runs in one transaction
 * that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/NpsScoreAfterAnotherSurveyTest.php
 */
class NpsScoreAfterAnotherSurveyTest extends TestCase
{
    private static ObjectManagerInterface $objectManager;

    private ResourceConnection $resource;

    private AdapterInterface $connection;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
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

    public function testALaterTextAnswerKeepsTheScoreAndALaterScoreReplacesIt(): void
    {
        $this->connection->insert(
            $this->resource->getTableName('customer_entity'),
            ['email' => uniqid('nps-', true) . '@example.com']
        );
        $customerId = (int) $this->connection->lastInsertId();

        $this->answer($customerId, '2026-12-01 10:00:00', ['score' => 2]);
        $this->answer($customerId, '2026-12-05 10:00:00', ['question_type' => 'text', 'response_text' => 'Blue']);
        $this->assertDetractor(true, $customerId);

        $this->answer($customerId, '2026-12-06 10:00:00', ['score' => 9]);
        $this->assertDetractor(false, $customerId);
    }

    private function assertDetractor(bool $expected, int $customerId): void
    {
        $condition = self::$objectManager->get(ConditionPool::class)->get('nps_score_at_most');

        self::assertSame($expected, $condition->isSatisfied(['customer_id' => $customerId], ['threshold' => '6']));
        self::assertSame($expected, in_array($customerId, $condition->resolveCustomerIds(['threshold' => '6']), true));
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function answer(int $customerId, string $at, array $answer): void
    {
        $this->connection->insert(
            $this->resource->getTableName('ordo_survey_prompt'),
            ['customer_id' => $customerId, 'question' => 'Question?', 'responded_at' => $at] + $answer
        );
    }
}
