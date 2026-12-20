<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Track;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Model\Context as ModelContext;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\Registry;
use Ordo\Automation\Controller\Track\ContentBlock;
use Ordo\Automation\Model\ContentBlock as ContentBlockModel;
use Ordo\Automation\Model\ContentBlock\Producer\PersonalizedProducerInterface;
use Ordo\Automation\Model\ContentBlock\Producer\ProducerInterface;
use Ordo\Automation\Model\ContentBlock\ProducerPool;
use Ordo\Automation\Model\ContentBlockRepository;
use Ordo\Automation\Test\Unit\Controller\AbstractFrontendActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class ContentBlockTest extends AbstractFrontendActionTestCase
{
    private CustomerSession $customerSession;
    private ContentBlockRepository $contentBlockRepository;
    private ProducerPool $producerPool;
    private Json $jsonResult;

    protected function setUp(): void
    {
        $this->customerSession = $this->createStub(CustomerSession::class);
        $this->contentBlockRepository = $this->createMock(ContentBlockRepository::class);
        $this->producerPool = $this->createStub(ProducerPool::class);
        $this->jsonResult = $this->createMock(Json::class);
    }

    private function makeController(): ContentBlock
    {
        $factory = $this->createStub(JsonFactory::class);
        $factory->method('create')->willReturn($this->jsonResult);

        return new ContentBlock(
            $this->makeContext(),
            $factory,
            $this->customerSession,
            $this->contentBlockRepository,
            $this->producerPool
        );
    }

    private function makeBlock(bool $enabled): ContentBlockModel
    {
        $resource = $this->createStub(AbstractDb::class);
        $resource->method('getIdFieldName')->willReturn('entity_id');
        $block = new ContentBlockModel(
            $this->createStub(ModelContext::class),
            $this->createStub(Registry::class),
            $resource
        );
        $block->setType('recommendations');
        $block->setEnabled($enabled);

        return $block;
    }

    private function expectResponse(array $data): void
    {
        $this->jsonResult->expects(self::once())->method('setData')->with($data)->willReturnSelf();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAGuestGetsLoggedInFalseAndNoLookup(): void
    {
        $controller = $this->makeController();
        $this->customerSession->method('isLoggedIn')->willReturn(false);
        $this->contentBlockRepository->expects(self::never())->method('getByIdentifier');
        $this->expectResponse(['logged_in' => false, 'html' => null]);

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testALoggedInCustomerGetsTheirOwnVariant(): void
    {
        $controller = $this->makeController();
        $this->customerSession->method('isLoggedIn')->willReturn(true);
        $this->customerSession->method('getCustomerId')->willReturn('42');
        $this->request->method('getParam')->with('identifier')->willReturn('home_recs');
        $block = $this->makeBlock(true);
        $this->contentBlockRepository->expects(self::once())->method('getByIdentifier')->with('home_recs')
            ->willReturn($block);
        $producer = $this->createMock(PersonalizedProducerInterface::class);
        $producer->expects(self::once())->method('render')->with($block, ['customer_id' => 42])
            ->willReturn('<p>For 42</p>');
        $this->producerPool->method('get')->willReturn($producer);
        $this->expectResponse(['logged_in' => true, 'html' => '<p>For 42</p>']);

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testTheIdentifierIsCutTo64Characters(): void
    {
        $controller = $this->makeController();
        $this->customerSession->method('isLoggedIn')->willReturn(true);
        $this->request->method('getParam')->willReturn(str_repeat('x', 80));
        $this->contentBlockRepository->expects(self::once())->method('getByIdentifier')
            ->with(str_repeat('x', 64))->willReturn(null);
        $this->expectResponse(['logged_in' => true, 'html' => null]);

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAMissingOrNonScalarIdentifierAnswersNullWithoutLookup(): void
    {
        $controller = $this->makeController();
        $this->customerSession->method('isLoggedIn')->willReturn(true);
        $this->request->method('getParam')->willReturn(['a']);
        $this->contentBlockRepository->expects(self::never())->method('getByIdentifier');
        $this->expectResponse(['logged_in' => true, 'html' => null]);

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testADisabledBlockAnswersNull(): void
    {
        $controller = $this->makeController();
        $this->customerSession->method('isLoggedIn')->willReturn(true);
        $this->request->method('getParam')->willReturn('home_recs');
        $this->contentBlockRepository->method('getByIdentifier')->willReturn($this->makeBlock(false));
        $this->expectResponse(['logged_in' => true, 'html' => null]);

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testANonPersonalizedBlockIsNotServed(): void
    {
        $controller = $this->makeController();
        $this->customerSession->method('isLoggedIn')->willReturn(true);
        $this->request->method('getParam')->willReturn('snippet');
        $this->contentBlockRepository->method('getByIdentifier')->willReturn($this->makeBlock(true));
        $producer = $this->createMock(ProducerInterface::class);
        $producer->expects(self::never())->method('render');
        $this->producerPool->method('get')->willReturn($producer);
        $this->expectResponse(['logged_in' => true, 'html' => null]);

        $controller->execute();
    }
}
