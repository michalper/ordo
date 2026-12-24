<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Integration;

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\ObjectManagerInterface;
use Ordo\Automation\Cron\PruneSurveyPrompts;
use Ordo\Automation\Model\Campaign\Condition\NpsScoreAtLeast;
use PHPUnit\Framework\TestCase;

/**
 * The daily cleanup must leave the answers that segments and conditions read. Runs the real cron
 * and the real condition on real rows.
 */
class PruneSurveyPromptsKeepsLatestAnswerTest extends TestCase
{
    private const int CUSTOMER = 987654321;
    private const string VISITOR = 'ordo-prune-survey-test';

    private static ObjectManagerInterface $objectManager;

    public static function setUpBeforeClass(): void
    {
        require_once BP . '/app/bootstrap.php';
        self::$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    }

    protected function tearDown(): void
    {
        $this->resource()->getConnection()->delete(
            $this->resource()->getTableName('ordo_survey_prompt'),
            ['visitor_id = ?' => self::VISITOR]
        );
    }

    public function testOnlyReplacedAndAnonymousAnswersGo(): void
    {
        $this->addAnswer('NPS old', 9, 40, null);
        $this->addAnswer('NPS old', 3, 60, null);
        $this->addAnswer('Colour?', null, 50, 'choice');
        $this->addAnswer('NPS old', null, 30, 'text');
        $this->addAnswer('NPS old', 10, 45, null, null);

        $condition = self::$objectManager->create(NpsScoreAtLeast::class);
        $context = ['customer_id' => self::CUSTOMER];
        self::assertTrue($condition->isSatisfied($context, ['threshold' => 9]));

        self::$objectManager->create(PruneSurveyPrompts::class)->execute();

        self::assertTrue($condition->isSatisfied($context, ['threshold' => 9]), 'The NPS answer must stay.');
        self::assertSame(['Colour?/', 'NPS old/', 'NPS old/9'], $this->answersLeft());
    }

    private function addAnswer(
        string $question,
        ?int $score,
        int $hoursAgo,
        ?string $type,
        ?int $customerId = self::CUSTOMER
    ): void {
        $this->resource()->getConnection()->insert($this->resource()->getTableName('ordo_survey_prompt'), [
            'customer_id' => $customerId,
            'visitor_id' => self::VISITOR,
            'question' => $question,
            'question_type' => $type,
            'score' => $score,
            'response_text' => $score === null ? 'blue' : null,
            'responded_at' => date('Y-m-d H:i:s', (int) strtotime("-{$hoursAgo} hours")),
        ]);
    }

    /**
     * @return string[]
     */
    private function answersLeft(): array
    {
        $connection = $this->resource()->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($this->resource()->getTableName('ordo_survey_prompt'), ['question', 'score'])
                ->where('visitor_id = ?', self::VISITOR)
                ->order(['question', 'score'])
        );

        return array_map(static fn (array $row): string => $row['question'] . '/' . $row['score'], $rows);
    }

    private function resource(): ResourceConnection
    {
        return self::$objectManager->get(ResourceConnection::class);
    }
}
