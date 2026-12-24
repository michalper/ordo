<?php

declare(strict_types=1);

namespace Ordo\Automation\Test\Mftf\Helper;

use Magento\FunctionalTestingFramework\Helper\Helper;

/**
 * Gives a customer two old answers to the same survey question, and confirms that
 * Cron\PruneSurveyPrompts deletes only the replaced one — no MFTF-reachable UI/API sets
 * responded_at directly (it's set purely by Controller\Track\SubmitSurveyResponse's own logic),
 * same reasoning as NotificationTestHelper for its own table.
 */
class SurveyPromptTestHelper extends Helper
{
    use DbConnectionTrait;

    private const NEWER_SCORE = 3;

    /**
     * Both answers are past the cron's 24-hour grace window.
     *
     * @throws \RuntimeException if the customer has no answer to start from
     */
    public function backdateAnswerAndAddNewerOne(
        int $customerId
    ): void {
        $pdo = $this->resolveDbConnection();

        $backdate = $pdo->prepare(
            'UPDATE ordo_survey_prompt SET responded_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 26 HOUR) '
            . 'WHERE customer_id = :customer_id AND responded_at IS NOT NULL'
        );
        $backdate->execute(['customer_id' => $customerId]);

        if ($backdate->rowCount() !== 1) {
            throw new \RuntimeException(sprintf('Expected one survey answer of customer_id=%d.', $customerId));
        }

        $addNewer = $pdo->prepare(
            'INSERT INTO ordo_survey_prompt '
            . '(customer_id, question, question_type, score, delivered_at, responded_at) '
            . 'SELECT customer_id, question, question_type, :score, delivered_at, '
            . 'DATE_ADD(responded_at, INTERVAL 1 HOUR) '
            . 'FROM ordo_survey_prompt WHERE customer_id = :customer_id'
        );
        $addNewer->execute(['score' => self::NEWER_SCORE, 'customer_id' => $customerId]);
    }

    /**
     * @throws \RuntimeException if the newer answer is gone or the replaced one is still there
     */
    public function assertOnlyNewerAnswerIsLeft(
        int $customerId
    ): void {
        $statement = $this->resolveDbConnection()->prepare(
            'SELECT score FROM ordo_survey_prompt WHERE customer_id = :customer_id'
        );
        $statement->execute(['customer_id' => $customerId]);
        $scores = array_map(intval(...), $statement->fetchAll(\PDO::FETCH_COLUMN));

        if ($scores !== [self::NEWER_SCORE]) {
            throw new \RuntimeException(sprintf(
                'Expected only the score %d of customer_id=%d, found: %s.',
                self::NEWER_SCORE,
                $customerId,
                implode(', ', $scores) ?: 'none'
            ));
        }
    }
}
