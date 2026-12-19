<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml\Segment;

use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Ordo\Automation\Controller\Adminhtml\Segment\OverlapCompute;
use Ordo\Automation\Model\Queue\SegmentAudienceSizePublisher;
use Ordo\Automation\Model\Segment\SegmentMemberStore;
use Ordo\Automation\Test\Unit\Controller\AbstractAdminActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

class OverlapComputeTest extends AbstractAdminActionTestCase
{
    private const string NOT_COMPUTED = 'The members of at least one of these segments have not been calculated yet.'
        . ' The calculation has been started - please compare again in a minute.';

    /**
     * @param array<string, mixed> $expected
     */
    private function executeWith(
        string $segmentIdA,
        string $segmentIdB,
        array $expected,
        SegmentMemberStore $memberStore,
        SegmentAudienceSizePublisher $publisher
    ): void {
        $context = $this->makeContext();
        $this->request->method('getParam')->willReturnMap([
            ['segment_id_a', null, $segmentIdA],
            ['segment_id_b', null, $segmentIdB],
        ]);

        $result = $this->createMock(Json::class);
        $result->expects(self::once())->method('setData')->with($expected)->willReturnSelf();
        $resultJsonFactory = $this->createStub(JsonFactory::class);
        $resultJsonFactory->method('create')->willReturn($result);

        (new OverlapCompute($context, $resultJsonFactory, $memberStore, $publisher))->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteCountsSizesAndIntersectionFromTheStoredMembership(): void
    {
        $memberStore = $this->createMock(SegmentMemberStore::class);
        $memberStore->method('getComputedAt')->willReturn('2026-12-19 10:00:00');
        $memberStore->method('countMembers')->willReturnMap([[1, 30], [2, 12]]);
        $memberStore->expects(self::once())->method('countSharedMembers')->with(1, 2)->willReturn(10);
        $publisher = $this->createMock(SegmentAudienceSizePublisher::class);
        $publisher->expects(self::never())->method('request');

        $this->executeWith('1', '2', [
            'size_a' => 30,
            'size_b' => 12,
            'intersection' => 10,
            'unique_a' => 20,
            'unique_b' => 2,
        ], $memberStore, $publisher);
    }

    /**
     * @return array<string, array{0: string|null, 1: string|null, 2: int[]}>
     */
    public static function notComputedProvider(): array
    {
        return [
            'A not computed' => [null, '2026-12-19 10:00:00', [1]],
            'B not computed' => ['2026-12-19 10:00:00', null, [2]],
            'neither computed' => [null, null, [1, 2]],
        ];
    }

    /**
     * @param int[] $expectedRequests
     */
    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('notComputedProvider')]
    public function testExecuteQueuesARecountAndAsksToRetryWhenAMembershipIsNotStoredYet(
        ?string $computedAtA,
        ?string $computedAtB,
        array $expectedRequests
    ): void {
        $memberStore = $this->createMock(SegmentMemberStore::class);
        $memberStore->method('getComputedAt')->willReturnMap([[1, $computedAtA], [2, $computedAtB]]);
        $memberStore->expects(self::never())->method('countMembers');
        $memberStore->expects(self::never())->method('countSharedMembers');
        $requested = [];
        $publisher = $this->createMock(SegmentAudienceSizePublisher::class);
        $publisher->method('request')->willReturnCallback(static function (int $segmentId) use (&$requested): bool {
            $requested[] = $segmentId;

            return true;
        });

        $this->executeWith('1', '2', ['error' => self::NOT_COMPUTED], $memberStore, $publisher);

        self::assertSame($expectedRequests, $requested);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function invalidPairProvider(): array
    {
        return [
            'same segment twice' => ['5', '5'],
            'missing A' => ['0', '7'],
            'missing B' => ['7', '0'],
            'negative' => ['-1', '7'],
        ];
    }

    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('invalidPairProvider')]
    public function testExecuteReturnsAnErrorForAnInvalidPairWithoutReadingMembership(string $a, string $b): void
    {
        $memberStore = $this->createMock(SegmentMemberStore::class);
        $memberStore->expects(self::never())->method('getComputedAt');
        $publisher = $this->createMock(SegmentAudienceSizePublisher::class);
        $publisher->expects(self::never())->method('request');

        $this->executeWith($a, $b, ['error' => 'Pick two different segments.'], $memberStore, $publisher);
    }
}
