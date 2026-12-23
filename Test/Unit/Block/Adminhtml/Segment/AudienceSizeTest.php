<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Block\Adminhtml\Segment;

use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Framework\UrlInterface;
use Ordo\Automation\Block\Adminhtml\Segment\AudienceSize;
use Ordo\Automation\Model\Segment;
use Ordo\Automation\Model\Segment\AudienceSizeRecountState;
use PHPUnit\Framework\TestCase;

/**
 * Backend\Block\Template's own constructor (AudienceSize's parent) falls back to
 * ObjectManager::getInstance()->get(...) for jsonHelper/directoryHelper whenever a subclass
 * doesn't forward them explicitly - which AudienceSize doesn't, since it only exposes
 * (Context, Registry, array $data). Stubbing the global ObjectManager singleton for the
 * duration of these tests (and restoring it in tearDown) is the same technique
 * Segment\BulkActionsTest uses for the equivalent problem there.
 */
class AudienceSizeTest extends TestCase
{
    private Registry $registry;
    private UrlInterface $urlBuilder;
    private AudienceSize $block;
    private AudienceSizeRecountState $recountState;
    private AuthorizationInterface $authorization;

    protected function setUp(): void
    {
        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturn($this->createStub(\stdClass::class));
        ObjectManager::setInstance($objectManager);

        $this->registry = $this->createStub(Registry::class);
        $this->urlBuilder = $this->createStub(UrlInterface::class);

        $context = $this->createStub(Context::class);
        $context->method('getUrlBuilder')->willReturn($this->urlBuilder);

        $this->authorization = $this->createStub(AuthorizationInterface::class);
        $context->method('getAuthorization')->willReturn($this->authorization);

        $this->recountState = $this->createStub(AudienceSizeRecountState::class);
        $this->block = new AudienceSize($context, $this->registry, $this->recountState);
    }

    protected function tearDown(): void
    {
        ObjectManager::setInstance($this->createStub(ObjectManagerInterface::class));
    }

    public function testGetSegmentReturnsNullWhenRegistryHoldsNoSegment(): void
    {
        $this->registry->method('registry')->willReturn(null);

        self::assertNull($this->block->getSegment());
        self::assertSame(0, $this->block->getSegmentId());
        self::assertFalse($this->block->isSegmentSaved());
    }

    public function testGetSegmentReturnsNullWhenRegistryHoldsSomethingElse(): void
    {
        $this->registry->method('registry')->willReturn(new \stdClass());

        self::assertNull($this->block->getSegment());
        self::assertSame(0, $this->block->getSegmentId());
        self::assertFalse($this->block->isSegmentSaved());
    }

    public function testGetSegmentReturnsTheSavedSegmentFromRegistry(): void
    {
        $segment = $this->createStub(Segment::class);
        $segment->method('getEntityId')->willReturn(7);
        $this->registry->method('registry')->willReturn($segment);

        self::assertSame($segment, $this->block->getSegment());
        self::assertSame(7, $this->block->getSegmentId());
        self::assertTrue($this->block->isSegmentSaved());
    }

    public function testGetAudienceSizeUrlBuildsControllerUrl(): void
    {
        $this->registry->method('registry')->willReturn(null);
        $this->urlBuilder->method('getUrl')->willReturnMap([
            ['*/segment/audienceSize', [], 'https://example.com/admin/ordo/segment/audienceSize/'],
        ]);

        self::assertSame(
            'https://example.com/admin/ordo/segment/audienceSize/',
            $this->block->getAudienceSizeUrl()
        );
    }

    public function testGetAudienceSizeStatusUrlBuildsControllerUrl(): void
    {
        $this->registry->method('registry')->willReturn(null);
        $this->urlBuilder->method('getUrl')->willReturnMap([
            ['*/segment/audienceSizeStatus', [], 'https://example.com/admin/ordo/segment/audienceSizeStatus/'],
        ]);

        self::assertSame(
            'https://example.com/admin/ordo/segment/audienceSizeStatus/',
            $this->block->getAudienceSizeStatusUrl()
        );
    }

    public function testGetStoredAudienceSizeReadsTheAlreadyLoadedSegment(): void
    {
        $segment = $this->createStub(Segment::class);
        $segment->method('getData')->willReturnMap([
            ['estimated_audience_size', null, '15'],
            ['audience_size_status', null, 'queued'],
            ['audience_size_requested_at', null, '2026-01-01 11:59:00'],
            ['audience_size_computed_at', null, '2026-01-01 10:00:00'],
        ]);
        $this->registry->method('registry')->willReturn($segment);
        $this->recountState->method('effectiveStatus')->willReturnMap([
            ['queued', '2026-01-01 11:59:00', 'queued'],
        ]);

        self::assertSame(
            ['status' => 'queued', 'size' => 15, 'computed_at' => '2026-01-01 10:00:00'],
            $this->block->getStoredAudienceSize()
        );
    }

    public function testGetStoredAudienceSizeForANeverComputedSegment(): void
    {
        $segment = $this->createStub(Segment::class);
        $segment->method('getData')->willReturn(null);
        $this->registry->method('registry')->willReturn($segment);
        $this->recountState->method('effectiveStatus')->willReturnMap([['', null, 'idle']]);

        self::assertSame(
            ['status' => 'idle', 'size' => null, 'computed_at' => ''],
            $this->block->getStoredAudienceSize()
        );
    }

    public function testTheListOfCustomersIsTheCustomerGridFilteredByTheSegment(): void
    {
        $segment = $this->createStub(Segment::class);
        $segment->method('getEntityId')->willReturn(7);
        $this->registry->method('registry')->willReturn($segment);
        $this->urlBuilder->method('getUrl')->willReturnMap([
            ['customer/index/index', ['_query' => ['filters' => ['ordo_segment_id' => 7]]], 'https://example.com/list'],
        ]);

        self::assertSame('https://example.com/list', $this->block->getCustomersUrl());
    }

    public function testTheListIsOfferedForASavedSegmentToAdminsWhoMaySeeCustomers(): void
    {
        $segmentId = 7;
        $allowed = true;
        $segment = $this->createStub(Segment::class);
        $segment->method('getEntityId')->willReturnCallback(function () use (&$segmentId) {
            return $segmentId;
        });
        $this->registry->method('registry')->willReturn($segment);
        $this->authorization->method('isAllowed')->willReturnCallback(
            function (string $resource) use (&$allowed): bool {
                return $allowed && $resource === 'Magento_Customer::manage';
            }
        );

        self::assertTrue($this->block->canShowCustomers());
        $allowed = false;
        self::assertFalse($this->block->canShowCustomers());
        $allowed = true;
        $segmentId = null;
        self::assertFalse($this->block->canShowCustomers());
    }

    public function testTheScriptGetsItsTexts(): void
    {
        self::assertSame([
            'size' => 'Matching customers: %1',
            'notCounted' => 'Not counted yet',
            'counting' => 'Counting…',
            'failed' => 'Could not count the customers. Try again.',
            'stillCounting' => 'Still counting. Come back in a few minutes.',
            'countedAt' => 'Counted %1',
            'changedHint' => 'You changed the conditions. Count again to see how many customers match now.',
            'previewHint' => 'With your unsaved changes. Save the segment to see the list of customers.',
        ], json_decode($this->block->getTextsJson(), true));
    }
}
