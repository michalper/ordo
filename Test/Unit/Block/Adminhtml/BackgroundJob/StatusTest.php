<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Block\Adminhtml\BackgroundJob;

use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\UrlInterface;
use Ordo\Automation\Block\Adminhtml\BackgroundJob\Status;
use Ordo\Automation\Model\BackgroundJob\BackgroundJobState;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Same global ObjectManager stub as Block\Adminhtml\Segment\AudienceSizeTest, for
 * Backend\Block\Template's own constructor fallbacks.
 */
class StatusTest extends TestCase
{
    private UrlInterface $urlBuilder;
    private BackgroundJobState $jobState;
    private Context $context;

    protected function setUp(): void
    {
        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturn($this->createStub(\stdClass::class));
        ObjectManager::setInstance($objectManager);

        $this->urlBuilder = $this->createStub(UrlInterface::class);
        $this->urlBuilder->method('getUrl')->willReturnCallback(static fn (string $route): string => 'https://admin.test/' . $route);
        $this->context = $this->createStub(Context::class);
        $this->context->method('getUrlBuilder')->willReturn($this->urlBuilder);
        $this->jobState = $this->createMock(BackgroundJobState::class);
    }

    protected function tearDown(): void
    {
        ObjectManager::setInstance($this->createStub(ObjectManagerInterface::class));
    }

    public function testExposesTheConfiguredUrlsLabelAndJobStatus(): void
    {
        $status = ['status' => 'queued', 'finished_at' => null, 'result' => null];
        $this->jobState->expects(self::once())->method('getStatus')->with('some_job')->willReturn($status);

        $block = new Status($this->context, $this->jobState, [
            'job_code' => 'some_job',
            'run_route' => 'ordo/thing/run',
            'status_route' => 'ordo/thing/status',
            'button_label' => 'Run Now',
        ]);

        self::assertSame('Ordo_Automation::background_job/status.phtml', $block->getTemplate());
        self::assertSame('https://admin.test/ordo/thing/run', $block->getRunUrl());
        self::assertSame('https://admin.test/ordo/thing/status', $block->getStatusUrl());
        self::assertSame('Run Now', $block->getButtonLabel());
        self::assertSame($status, $block->getJobStatus());
        self::assertSame('', $block->getConfirmText());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExposesTheConfirmationQuestion(): void
    {
        $block = new Status($this->context, $this->jobState, ['confirm_text' => 'Sure?']);

        self::assertSame('Sure?', $block->getConfirmText());
    }

    public function testMissingOrNonStringArgumentsReadAsEmpty(): void
    {
        $this->jobState->expects(self::once())->method('getStatus')->with('')
            ->willReturn(['status' => 'idle', 'finished_at' => null, 'result' => null]);

        $block = new Status($this->context, $this->jobState, ['button_label' => ['not', 'a', 'string']]);

        self::assertSame('', $block->getButtonLabel());
        $block->getJobStatus();
    }
}
