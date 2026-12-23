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
 * A survey answer typed in another letter case matches for one customer as it does for a whole
 * segment. Everything runs in one transaction that is rolled back.
 *
 * Run from the Magento root: vendor/bin/phpunit --bootstrap app/bootstrap.php
 * vendor/michalper/ordo/Test/Integration/SurveyAnswerIgnoresCaseTest.php
 */
class SurveyAnswerIgnoresCaseTest extends TestCase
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

    public function testOneCustomerAndTheWholeSegmentGiveTheSameAnswer(): void
    {
        $this->connection->insert(
            $this->resource->getTableName('customer_entity'),
            ['email' => uniqid('survey-', true) . '@example.com']
        );
        $customerId = (int) $this->connection->lastInsertId();
        $question = uniqid('Colour? ');
        $this->connection->insert($this->resource->getTableName('ordo_survey_prompt'), [
            'customer_id' => $customerId,
            'question' => $question,
            'question_type' => 'text',
            'response_text' => 'Żółty',
            'responded_at' => '2026-12-05 10:00:00',
        ]);
        $condition = self::$objectManager->get(ConditionPool::class)->get('survey_response_equals');

        foreach (['Żółty' => true, 'żÓŁTY' => true, 'Blue' => false] as $expected => $matches) {
            $params = ['question' => $question, 'response_text' => $expected];
            self::assertSame($matches, $condition->isSatisfied(['customer_id' => $customerId], $params));
            self::assertSame($matches ? [$customerId] : [], $condition->resolveCustomerIds($params));
        }
    }
}
