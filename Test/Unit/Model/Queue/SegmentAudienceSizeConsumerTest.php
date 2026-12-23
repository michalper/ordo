<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Queue;

use Ordo\Automation\Model\Queue\SegmentAudienceSizeConsumer;
use Ordo\Automation\Model\Segment\SegmentAudienceSizeRecalculator;
use Ordo\Automation\Model\Segment\SegmentCountPreview;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SegmentAudienceSizeConsumerTest extends TestCase
{
    public function testRecountsTheSegmentFromTheMessage(): void
    {
        $recalculator = $this->createMock(SegmentAudienceSizeRecalculator::class);
        $recalculator->expects(self::once())->method('recalculateQueued')->with(12)->willReturn(3);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        (new SegmentAudienceSizeConsumer($recalculator, $this->unusedPreview(), $logger))->execute('12');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidMessageProvider(): array
    {
        return ['empty' => [''], 'zero' => ['0'], 'negative' => ['-3'], 'garbage' => ['abc']];
    }

    #[DataProvider('invalidMessageProvider')]
    public function testDropsAMessageWithoutAValidSegmentId(string $message): void
    {
        $recalculator = $this->createMock(SegmentAudienceSizeRecalculator::class);
        $recalculator->expects(self::never())->method('recalculateQueued');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Ordo_Automation: dropped an audience size recount message with no valid segment id: "' . $message . '"'
        );

        (new SegmentAudienceSizeConsumer($recalculator, $this->unusedPreview(), $logger))->execute($message);
    }

    public function testLogsAFailedRecountInsteadOfCrashingTheConsumer(): void
    {
        $recalculator = $this->createStub(SegmentAudienceSizeRecalculator::class);
        $recalculator->method('recalculateQueued')->willThrowException(new \RuntimeException('db gone'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Ordo_Automation: audience size recount for segment #5 failed: db gone'
        );

        (new SegmentAudienceSizeConsumer($recalculator, $this->unusedPreview(), $logger))->execute('5');
    }

    public function testCountsUnsavedConditions(): void
    {
        $recalculator = $this->createMock(SegmentAudienceSizeRecalculator::class);
        $recalculator->expects(self::never())->method('recalculateQueued');
        $preview = $this->createMock(SegmentCountPreview::class);
        $preview->expects(self::once())->method('count')->with('preview:4:abc');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        (new SegmentAudienceSizeConsumer($recalculator, $preview, $logger))->execute('preview:4:abc');
    }

    public function testLogsAFailedCountOfUnsavedConditions(): void
    {
        $preview = $this->createStub(SegmentCountPreview::class);
        $preview->method('count')->willThrowException(new \RuntimeException('db gone'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Ordo_Automation: counting customers for unsaved segment conditions failed: db gone'
        );

        (new SegmentAudienceSizeConsumer(
            $this->createStub(SegmentAudienceSizeRecalculator::class),
            $preview,
            $logger
        ))->execute('preview:4:abc');
    }

    private function unusedPreview(): SegmentCountPreview
    {
        $preview = $this->createMock(SegmentCountPreview::class);
        $preview->expects(self::never())->method('count');

        return $preview;
    }
}
