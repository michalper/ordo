<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Block\Adminhtml\Rfm;

use Ordo\Automation\Block\Adminhtml\Rfm\ScoresStatusViewModel;
use Ordo\Automation\Model\Rfm\RfmCalculator;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class ScoresStatusViewModelTest extends TestCase
{
    #[TestWith(['2026-12-19 01:00:05'])]
    #[TestWith([null])]
    public function testReturnsWhenTheStoredScoresWereLastCalculated(?string $computedAt): void
    {
        $rfmCalculator = $this->createStub(RfmCalculator::class);
        $rfmCalculator->method('getScoresComputedAt')->willReturn($computedAt);

        self::assertSame($computedAt, (new ScoresStatusViewModel($rfmCalculator))->getScoresComputedAt());
    }
}
