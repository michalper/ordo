<?php
declare(strict_types=1);

namespace Ordo\Automation\Block\Adminhtml\Rfm;

use Magento\Framework\View\Element\Block\ArgumentInterface;
use Ordo\Automation\Model\Rfm\RfmCalculator;

/**
 * Tells the RFM report reader how fresh the grid is: the grid shows the scores the nightly
 * Cron\RecomputeRfmScores stored, not a live calculation, so the header says when they were
 * calculated - or that they have not been calculated yet on a fresh install.
 */
class ScoresStatusViewModel implements ArgumentInterface
{
    public function __construct(
        private readonly RfmCalculator $rfmCalculator
    ) {
    }

    public function getScoresComputedAt(): ?string
    {
        return $this->rfmCalculator->getScoresComputedAt();
    }
}
