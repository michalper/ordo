<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\Campaign\Action;

use Ordo\Automation\Model\Campaign\Action\AddProductRecommendations;
use Ordo\Automation\Model\Campaign\CustomerStoreRunner;
use Ordo\Automation\Model\Recommendation\ProductRecommendationRenderer;
use Ordo\Automation\Model\Recommendation\ProductRecommender;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

class AddProductRecommendationsTest extends TestCase
{
    private ProductRecommender&\PHPUnit\Framework\MockObject\MockObject $productRecommender;
    private ProductRecommendationRenderer&\PHPUnit\Framework\MockObject\MockObject $productRecommendationRenderer;
    private AddProductRecommendations $action;
    /** @var int[] customers whose store the products were rendered in */
    private array $ranFor = [];

    protected function setUp(): void
    {
        $this->productRecommender = $this->createMock(ProductRecommender::class);
        $this->productRecommendationRenderer = $this->createMock(ProductRecommendationRenderer::class);
        $customerStoreRunner = $this->createStub(CustomerStoreRunner::class);
        $customerStoreRunner->method('run')->willReturnCallback(
            fn (int $customerId, callable $callback): mixed => $callback($this->ranFor[] = $customerId)
        );
        $this->action = new AddProductRecommendations(
            $this->productRecommender,
            $this->productRecommendationRenderer,
            $customerStoreRunner
        );
    }

    public function testDoesNothingWhenCustomerIdIsMissing(): void
    {
        $this->productRecommender->expects(self::never())->method('getRecommendedSkus');
        $this->productRecommendationRenderer->expects(self::never())->method('render');

        $context = [];
        $this->action->execute($context, []);

        self::assertArrayNotHasKey('recommended_products_html', $context);
        self::assertArrayNotHasKey('recommended_products_text', $context);
    }

    public function testDoesNothingWhenCustomerIdIsZero(): void
    {
        $this->productRecommender->expects(self::never())->method('getRecommendedSkus');
        $this->productRecommendationRenderer->expects(self::never())->method('render');

        $context = ['customer_id' => 0];
        $this->action->execute($context, []);
    }

    public function testUsesDefaultCountOfFourWhenParamsAreMissing(): void
    {
        $this->productRecommender->expects(self::once())
            ->method('getRecommendedSkus')
            ->with(42, 4)
            ->willReturn(['SKU-1']);
        $this->productRecommendationRenderer->expects(self::once())
            ->method('render')
            ->with(['SKU-1'])
            ->willReturn(['html' => '<div>html</div>', 'text' => 'plain text']);

        $context = ['customer_id' => 42];
        $this->action->execute($context, []);

        self::assertSame([42], $this->ranFor);
        self::assertSame('<div>html</div>', $context['recommended_products_html']);
        self::assertSame('plain text', $context['recommended_products_text']);
    }

    public function testUsesDefaultCountWhenCountIsNonNumericOrZero(): void
    {
        $this->productRecommender->expects(self::once())
            ->method('getRecommendedSkus')
            ->with(42, 4)
            ->willReturn([]);
        $this->productRecommendationRenderer->expects(self::once())->method('render')
            ->willReturn(['html' => '', 'text' => '']);

        $context = ['customer_id' => 42];
        $this->action->execute($context, ['count' => 'not-a-number']);
    }

    public function testHonorsCustomCountParam(): void
    {
        $this->productRecommender->expects(self::once())
            ->method('getRecommendedSkus')
            ->with(42, 8)
            ->willReturn([]);
        $this->productRecommendationRenderer->expects(self::once())->method('render')
            ->willReturn(['html' => '', 'text' => '']);

        $context = ['customer_id' => 42];
        $this->action->execute($context, ['count' => '8']);
    }

    public function testSetsEmptyRecommendedProductsHtmlAndTextWhenRendererReturnsEmptyStrings(): void
    {
        $this->productRecommender->expects(self::once())->method('getRecommendedSkus')->willReturn([]);
        $this->productRecommendationRenderer->expects(self::once())->method('render')
            ->willReturn(['html' => '', 'text' => '']);

        $context = ['customer_id' => 42];
        $this->action->execute($context, []);

        self::assertSame('', $context['recommended_products_html']);
        self::assertSame('', $context['recommended_products_text']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testGetParamFieldsListsCount(): void
    {
        self::assertSame(['count'], array_column($this->action->getParamFields(), 'name'));
    }
}
