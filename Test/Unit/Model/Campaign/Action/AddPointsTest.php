<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign\Action;

use Ordo\Automation\Model\Campaign\Action\AddPoints;
use Ordo\Automation\Model\CustomerScoreManager;
use Ordo\Automation\Model\ScoreThresholdNotifier;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

class AddPointsTest extends TestCase
{
    private CustomerScoreManager&\PHPUnit\Framework\MockObject\MockObject $customerScoreManager;
    private ScoreThresholdNotifier&\PHPUnit\Framework\MockObject\MockObject $scoreThresholdNotifier;
    private AddPoints $action;

    protected function setUp(): void
    {
        $this->customerScoreManager = $this->createMock(CustomerScoreManager::class);
        $this->scoreThresholdNotifier = $this->createMock(ScoreThresholdNotifier::class);
        $this->action = new AddPoints($this->customerScoreManager, $this->scoreThresholdNotifier);
    }

    public function testAddsTheConfiguredPointsToTheCustomerInContext(): void
    {
        $this->customerScoreManager->expects(self::once())->method('addPoints')->with(42, 10)->willReturn(45);
        $this->scoreThresholdNotifier->expects(self::once())->method('notifyIfCrossed')->with(42, 45, 55);

        $context = ['customer_id' => 42];
        $this->action->execute($context, ['points' => '10']);
    }

    public function testAcceptsNegativePointsAsAPenalty(): void
    {
        $this->customerScoreManager->expects(self::once())->method('addPoints')->with(42, -5)->willReturn(45);
        $this->scoreThresholdNotifier->expects(self::once())->method('notifyIfCrossed')->with(42, 45, 40);

        $context = ['customer_id' => 42];
        $this->action->execute($context, ['points' => '-5']);
    }

    /**
     * A threshold campaign that takes 60 points away and gives them back must not start itself again.
     */
    public function testACampaignStartedByTheThresholdDoesNotRaiseItAgain(): void
    {
        $this->customerScoreManager->expects(self::once())->method('addPoints')->with(42, 60)->willReturn(0);
        $this->scoreThresholdNotifier->expects(self::never())->method('notifyIfCrossed');

        $context = ['customer_id' => 42, '_score_threshold_crossed' => true];
        $this->action->execute($context, ['points' => '60']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDoesNothingWhenContextIsMissingCustomerId(): void
    {
        $this->customerScoreManager->expects(self::never())->method('addPoints');

        $context = [];
        $this->action->execute($context, ['points' => '10']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDoesNothingWhenPointsIsZeroOrMissing(): void
    {
        $this->customerScoreManager->expects(self::never())->method('addPoints');

        $context = ['customer_id' => 42];
        $this->action->execute($context, []);
        $this->action->execute($context, ['points' => '0']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetParamFieldsListsPoints(): void
    {
        self::assertSame(['points'], array_column($this->action->getParamFields(), 'name'));
    }
}
