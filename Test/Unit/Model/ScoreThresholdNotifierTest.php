<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model;

use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\ScoreThresholdNotifier;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class ScoreThresholdNotifierTest extends TestCase
{
    #[TestWith([true, 49, 50, 1])]
    #[TestWith([true, 0, 60, 1])]
    #[TestWith([true, 0, 49, 0])]
    #[TestWith([true, 50, 60, 0])]
    #[TestWith([true, 60, 40, 0])]
    #[TestWith([false, 0, 60, 0])]
    public function testRaisesTheEventOnlyWhenTheThresholdIsCrossedUpwards(
        bool $isEnabled,
        int $before,
        int $after,
        int $events
    ): void {
        $config = $this->createStub(Config::class);
        $config->method('isLeadScoringEnabled')->willReturn($isEnabled);
        $config->method('getScoreThreshold')->willReturn(50);
        $eventManager = $this->createMock(EventManagerInterface::class);
        $eventManager->expects(self::exactly($events))->method('dispatch')
            ->with('ordo_customer_score_threshold_crossed', ['customer_id' => 42]);

        (new ScoreThresholdNotifier($config, $eventManager))->notifyIfCrossed(42, $before, $after);
    }
}
