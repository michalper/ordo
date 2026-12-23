<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Adminhtml\Segment;

use Magento\User\Model\Authorization\AdminSessionUserContext;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Ordo\Automation\Controller\Adminhtml\Segment\CountPreview;
use Ordo\Automation\Controller\Adminhtml\Segment\CountPreviewStatus;
use Ordo\Automation\Model\Segment\SegmentCountPreview;
use Ordo\Automation\Test\Unit\Controller\AbstractAdminActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

class CountPreviewTest extends AbstractAdminActionTestCase
{
    /** @var array<int, int> */
    private array $codes = [];

    /** @var array<int, mixed> */
    private array $answers = [];

    public function testCountingIsPostOnlyAndTheStatusGetOnly(): void
    {
        self::assertTrue(is_subclass_of(CountPreview::class, HttpPostActionInterface::class));
        self::assertFalse(is_subclass_of(CountPreview::class, HttpGetActionInterface::class));
        self::assertTrue(is_subclass_of(CountPreviewStatus::class, HttpGetActionInterface::class));
        self::assertFalse(is_subclass_of(CountPreviewStatus::class, HttpPostActionInterface::class));
    }

    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    public static function segmentIdProvider(): array
    {
        return ['edited' => ['9', 9], 'new' => ['0', 0], 'garbage' => ['x', 0], 'missing' => [null, 0]];
    }

    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('segmentIdProvider')]
    public function testQueuesWhatTheFormHoldsForTheSignedInAdmin(mixed $posted, int $segmentId): void
    {
        $context = $this->makeContext();
        $this->request->method('getParam')->willReturnMap([
            ['segment_id', null, $posted],
            ['definition', null, '{"condition_logic":"any"}'],
        ]);
        $preview = $this->createMock(SegmentCountPreview::class);
        $preview->expects(self::once())->method('request')
            ->with(4, $segmentId, ['condition_logic' => 'any'])->willReturn('abc');

        (new CountPreview($context, $this->jsonFactory(), $preview, $this->signedIn()))->execute();

        self::assertSame([['status' => 'queued', 'token' => 'abc']], $this->answers);
        self::assertSame([], $this->codes);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unreadableDefinitionProvider(): array
    {
        return ['missing' => [null], 'not json' => ['{'], 'not a list' => ['5'], 'array' => [['x']]];
    }

    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('unreadableDefinitionProvider')]
    public function testAnUnreadableFormIsRefused(mixed $definition): void
    {
        $context = $this->makeContext();
        $this->request->method('getParam')->willReturnMap([
            ['segment_id', null, '9'],
            ['definition', null, $definition],
        ]);
        $preview = $this->createMock(SegmentCountPreview::class);
        $preview->expects(self::never())->method('request');

        (new CountPreview($context, $this->jsonFactory(), $preview, $this->signedIn()))->execute();

        self::assertSame([400], $this->codes);
        self::assertSame([['status' => 'failed']], $this->answers);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testStatusOfTheAdminsOwnCount(): void
    {
        $context = $this->makeContext();
        $this->request->method('getParam')->willReturnMap([['token', null, 'abc']]);
        $preview = $this->createMock(SegmentCountPreview::class);
        $preview->expects(self::once())->method('getStatus')->with(4, 'abc')
            ->willReturn(['status' => 'done', 'size' => 3]);

        (new CountPreviewStatus($context, $this->jsonFactory(), $preview, $this->signedIn()))->execute();

        self::assertSame([['status' => 'done', 'size' => 3]], $this->answers);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAReplacedCountHasFailed(): void
    {
        $context = $this->makeContext();
        $this->request->method('getParam')->willReturnMap([['token', null, ['x']]]);
        $preview = $this->createMock(SegmentCountPreview::class);
        $preview->expects(self::once())->method('getStatus')->with(4, '')->willReturn(null);

        (new CountPreviewStatus($context, $this->jsonFactory(), $preview, $this->signedIn()))->execute();

        self::assertSame([['status' => 'failed', 'size' => null]], $this->answers);
    }

    private function signedIn(): AdminSessionUserContext
    {
        $userContext = $this->createStub(AdminSessionUserContext::class);
        $userContext->method('getUserId')->willReturn(4);

        return $userContext;
    }

    private function jsonFactory(): JsonFactory
    {
        $result = $this->createStub(Json::class);
        $result->method('setHttpResponseCode')->willReturnCallback(function (int $code) use ($result): Json {
            $this->codes[] = $code;
            return $result;
        });
        $result->method('setData')->willReturnCallback(function (mixed $data) use ($result): Json {
            $this->answers[] = $data;
            return $result;
        });
        $factory = $this->createStub(JsonFactory::class);
        $factory->method('create')->willReturn($result);

        return $factory;
    }
}
