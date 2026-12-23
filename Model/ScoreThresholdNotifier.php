<?php
declare(strict_types=1);

namespace Ordo\Automation\Model;

use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Ordo\Automation\Helper\Config;

/**
 * Raises "ordo_customer_score_threshold_crossed" when a score change takes a customer from below
 * the lead score threshold to it or above - whatever changed the score.
 */
class ScoreThresholdNotifier
{
    public function __construct(
        private readonly Config $config,
        private readonly EventManagerInterface $eventManager
    ) {
    }

    public function notifyIfCrossed(int $customerId, int $scoreBefore, int $scoreAfter): void
    {
        if (!$this->config->isLeadScoringEnabled()) {
            return;
        }

        $threshold = $this->config->getScoreThreshold();
        if ($scoreBefore < $threshold && $scoreAfter >= $threshold) {
            $this->eventManager->dispatch('ordo_customer_score_threshold_crossed', ['customer_id' => $customerId]);
        }
    }
}
