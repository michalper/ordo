<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Block\Frontend\ContentBlock;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\Escaper;
use Magento\Framework\UrlInterface;
use Magento\Framework\ZendEscaper;
use Magento\Framework\View\Asset\Repository as AssetRepository;
use Magento\Framework\Model\Context as ModelContext;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\Template\Context;
use Ordo\Automation\Block\Frontend\ContentBlock\Render;
use Ordo\Automation\Model\ContentBlock;
use Ordo\Automation\Model\ContentBlock\Producer\PersonalizedProducerInterface;
use Ordo\Automation\Model\ContentBlock\Producer\ProducerInterface;
use Ordo\Automation\Model\ContentBlock\ProducerPool;
use Ordo\Automation\Model\ContentBlockRepository;
use Ordo\Automation\Model\Recommendation\RenderedProductIds;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

class RenderTest extends TestCase
{
    private ContentBlockRepository&\PHPUnit\Framework\MockObject\MockObject $contentBlockRepository;
    private ProducerPool&\PHPUnit\Framework\MockObject\MockObject $producerPool;
    private CustomerSession&\PHPUnit\Framework\MockObject\MockObject $customerSession;
    private RenderedProductIds $renderedProductIds;

    protected function setUp(): void
    {
        $this->contentBlockRepository = $this->createMock(ContentBlockRepository::class);
        $this->producerPool = $this->createMock(ProducerPool::class);
        $this->customerSession = $this->createMock(CustomerSession::class);
        $this->renderedProductIds = new RenderedProductIds();
    }

    private function makeBlock(array $data = []): Render
    {
        $urlBuilder = $this->createStub(UrlInterface::class);
        $urlBuilder->method('getUrl')->willReturnMap([
            ['ordo/track/contentblock', [], 'https://shop.test/ordo/track/contentblock/'],
        ]);
        $assetRepository = $this->createStub(AssetRepository::class);
        $assetRepository->method('getUrlWithParams')->willReturnCallback(
            static fn (string $fileId): string => 'https://shop.test/static/' . $fileId
        );
        $context = $this->createStub(Context::class);
        $context->method('getEscaper')->willReturn(new Escaper());
        $context->method('getUrlBuilder')->willReturn($urlBuilder);
        $context->method('getAssetRepository')->willReturn($assetRepository);
        $context->method('getRequest')->willReturn($this->createStub(RequestInterface::class));

        return new Render(
            $context,
            $this->contentBlockRepository,
            $this->producerPool,
            $this->customerSession,
            $this->renderedProductIds,
            $data
        );
    }

    private function makeContentBlock(string $type, bool $enabled, ?int $id = null): ContentBlock
    {
        $resource = $this->createStub(AbstractDb::class);
        $resource->method('getIdFieldName')->willReturn('entity_id');

        $contentBlock = new ContentBlock(
            $this->createStub(ModelContext::class),
            $this->createStub(Registry::class),
            $resource
        );
        $contentBlock->setType($type);
        $contentBlock->setEnabled($enabled);
        if ($id !== null) {
            $contentBlock->setData('entity_id', $id);
        }

        return $contentBlock;
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testEmptyIdentifierRendersNothingWithoutLookup(): void
    {
        $this->contentBlockRepository->expects(self::never())->method('getByIdentifier');

        self::assertSame('', $this->makeBlock()->getContentHtml());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testUnknownIdentifierRendersNothing(): void
    {
        $this->contentBlockRepository->expects(self::once())
            ->method('getByIdentifier')->with('missing')->willReturn(null);
        $this->producerPool->expects(self::never())->method('get');

        self::assertSame('', $this->makeBlock(['identifier' => 'missing'])->getContentHtml());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDisabledBlockRendersNothing(): void
    {
        $block = $this->makeContentBlock('recommendations', false);
        $this->contentBlockRepository->method('getByIdentifier')->willReturn($block);
        $this->producerPool->expects(self::never())->method('get');

        self::assertSame('', $this->makeBlock(['identifier' => 'homepage_recs'])->getContentHtml());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testMissingProducerRendersNothing(): void
    {
        $block = $this->makeContentBlock('unregistered_type', true);
        $this->contentBlockRepository->method('getByIdentifier')->willReturn($block);
        $this->producerPool->expects(self::once())->method('get')->with('unregistered_type')->willReturn(null);

        self::assertSame('', $this->makeBlock(['identifier' => 'homepage_recs'])->getContentHtml());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAnonymousVisitorRendersWithoutCustomerIdInContext(): void
    {
        $block = $this->makeContentBlock('recommendations', true);
        $this->contentBlockRepository->method('getByIdentifier')->willReturn($block);
        $this->customerSession->method('isLoggedIn')->willReturn(false);

        $producer = $this->createMock(ProducerInterface::class);
        $producer->expects(self::once())->method('render')->with($block, [])->willReturn('<p>Anon</p>');
        $this->producerPool->method('get')->willReturn($producer);

        self::assertSame('<p>Anon</p>', $this->makeBlock(['identifier' => 'homepage_recs'])->getContentHtml());
    }

    /**
     * _toHtml() is Template's own hook (AbstractBlock::toHtml()'s pipeline calls it, never a
     * test directly) - reflection is the only way to exercise this one-line delegation without
     * wiring up that entire pipeline (event manager, scope config, block cache) for no reason.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testToHtmlDelegatesToGetContentHtml(): void
    {
        $block = $this->makeContentBlock('recommendations', true);
        $this->contentBlockRepository->method('getByIdentifier')->willReturn($block);
        $this->customerSession->method('isLoggedIn')->willReturn(false);

        $producer = $this->createStub(ProducerInterface::class);
        $producer->method('render')->willReturn('<p>Rec</p>');
        $this->producerPool->method('get')->willReturn($producer);

        $render = $this->makeBlock(['identifier' => 'homepage_recs']);

        $toHtml = new \ReflectionMethod($render, '_toHtml');

        self::assertSame('<p>Rec</p>', $toHtml->invoke($render));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testLoggedInCustomerIdIsForwardedInContext(): void
    {
        $block = $this->makeContentBlock('recommendations', true);
        $this->contentBlockRepository->method('getByIdentifier')->willReturn($block);
        $this->customerSession->method('isLoggedIn')->willReturn(true);
        $this->customerSession->method('getCustomerId')->willReturn(42);

        $producer = $this->createMock(ProducerInterface::class);
        $producer->expects(self::once())->method('render')->with($block, ['customer_id' => 42])
            ->willReturn('<p>Hi 42</p>');
        $this->producerPool->method('get')->willReturn($producer);

        self::assertSame('<p>Hi 42</p>', $this->makeBlock(['identifier' => 'homepage_recs'])->getContentHtml());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testIdentitiesAreTheContentBlockAndEveryProductItRendered(): void
    {
        $block = $this->makeContentBlock('product_feed', true, 5);
        $this->contentBlockRepository->method('getByIdentifier')->willReturn($block);
        $this->customerSession->method('isLoggedIn')->willReturn(false);

        $producer = $this->createStub(ProducerInterface::class);
        $producer->method('render')->willReturnCallback(function (): string {
            // What ProductRecommendationRenderer does for each product it puts in the HTML.
            $this->renderedProductIds->record(21);
            $this->renderedProductIds->record(34);
            return '<p>Feed</p>';
        });
        $this->producerPool->method('get')->willReturn($producer);

        $render = $this->makeBlock(['identifier' => 'homepage_feed']);
        self::assertSame([], $render->getIdentities(), 'nothing known before rendering');

        $render->getContentHtml();

        self::assertSame(['ordo_content_block_5', 'cat_p_21', 'cat_p_34'], $render->getIdentities());
        self::assertSame([], $this->renderedProductIds->end(), 'recording stopped after rendering');
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testRecordingStopsEvenWhenTheProducerThrows(): void
    {
        $block = $this->makeContentBlock('product_feed', true, 5);
        $this->contentBlockRepository->method('getByIdentifier')->willReturn($block);
        $producer = $this->createStub(ProducerInterface::class);
        $producer->method('render')->willThrowException(new \RuntimeException('boom'));
        $this->producerPool->method('get')->willReturn($producer);

        try {
            $this->makeBlock(['identifier' => 'homepage_feed'])->getContentHtml();
            self::fail('expected the producer exception to propagate');
        } catch (\RuntimeException) {
            $this->renderedProductIds->record(99);
            self::assertSame([], $this->renderedProductIds->end());
        }
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testADisabledBlockIsStillTaggedSoEnablingItPurgesThePage(): void
    {
        $block = $this->makeContentBlock('product_feed', false, 8);
        $this->contentBlockRepository->method('getByIdentifier')->willReturn($block);

        $render = $this->makeBlock(['identifier' => 'homepage_feed']);
        $render->getContentHtml();

        self::assertSame(['ordo_content_block_8'], $render->getIdentities());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAPersonalizedBlockRenderedForAGuestIsWrappedForTheLazyLoad(): void
    {
        // Escaper::escapeHtmlAttr() looks up the inline translator and its own escaper through the
        // global object manager.
        $translateInline = $this->createStub(InlineInterface::class);
        $translateInline->method('isAllowed')->willReturn(false);
        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturnMap([
            [InlineInterface::class, $translateInline],
            [ZendEscaper::class, new ZendEscaper()],
        ]);
        ObjectManager::setInstance($objectManager);

        $block = $this->makeContentBlock('recommendations', true);
        $this->contentBlockRepository->method('getByIdentifier')->willReturn($block);
        $this->customerSession->method('isLoggedIn')->willReturn(false);

        $producer = $this->createMock(PersonalizedProducerInterface::class);
        $producer->expects(self::once())->method('render')->with($block, [])->willReturn('<p>Best sellers</p>');
        $this->producerPool->method('get')->willReturn($producer);

        self::assertSame(
            '<div class="ordo-content-block" data-ordo-personalized-block="home&quot;recs"'
            . ' data-ordo-personalized-url="https&#x3A;&#x2F;&#x2F;shop.test&#x2F;ordo&#x2F;track&#x2F;contentblock&#x2F;">'
            . '<p>Best sellers</p></div>'
            . '<script src="https&#x3A;&#x2F;&#x2F;shop.test&#x2F;static&#x2F;Ordo_Automation&#x3A;&#x3A;js&#x2F;'
            . 'content-block-personalize.js" defer></script>',
            $this->makeBlock(['identifier' => 'home"recs'])->getContentHtml()
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAPersonalizedBlockRenderedForALoggedInCustomerIsInlineWithoutAPlaceholder(): void
    {
        $block = $this->makeContentBlock('recommendations', true);
        $this->contentBlockRepository->method('getByIdentifier')->willReturn($block);
        $this->customerSession->method('isLoggedIn')->willReturn(true);
        $this->customerSession->method('getCustomerId')->willReturn(42);

        $producer = $this->createStub(PersonalizedProducerInterface::class);
        $producer->method('render')->willReturn('<p>For 42</p>');
        $this->producerPool->method('get')->willReturn($producer);

        self::assertSame('<p>For 42</p>', $this->makeBlock(['identifier' => 'homepage_recs'])->getContentHtml());
    }
}
