<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Controller\Track;

use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Ordo\Automation\Controller\Track\LowStock;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Track\CacheableTrackResponse;
use Ordo\Automation\Model\Track\ProductStockChecker;
use Ordo\Automation\Test\Unit\Controller\AbstractFrontendActionTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class LowStockTest extends AbstractFrontendActionTestCase
{
    private JsonFactory $resultJsonFactory;
    private ProductResource $productResource;
    private ProductStockChecker $productStockChecker;
    private Config $config;
    private Json $jsonResult;

    protected function setUp(): void
    {
        $this->resultJsonFactory = $this->createStub(JsonFactory::class);
        $this->productResource = $this->createMock(ProductResource::class);
        $this->productStockChecker = $this->createMock(ProductStockChecker::class);
        $this->config = $this->createStub(Config::class);

        $this->jsonResult = $this->createMock(Json::class);
        $this->jsonResult->method('setData')->willReturnSelf();
        $this->resultJsonFactory->method('create')->willReturn($this->jsonResult);
    }

    private function makeController(): LowStock
    {
        return new LowStock(
            $this->makeContext(),
            $this->resultJsonFactory,
            $this->productResource,
            $this->productStockChecker,
            $this->config,
            new CacheableTrackResponse()
        );
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteReturnsNullMessageWhenDisabled(): void
    {
        $controller = $this->makeController();
        $this->config->method('isLowStockWidgetEnabled')->willReturn(false);

        $this->jsonResult->expects(self::once())->method('setData')->with(['message' => null]);
        $this->productResource->expects(self::never())->method('getIdBySku');

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteReturnsNullMessageWhenSkuMissing(): void
    {
        $controller = $this->makeController();
        $this->config->method('isLowStockWidgetEnabled')->willReturn(true);
        $this->request->method('getParam')->with('sku')->willReturn(null);

        $this->jsonResult->expects(self::once())->method('setData')->with(['message' => null]);
        $this->productResource->expects(self::never())->method('getIdBySku');

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteReturnsNullMessageWhenSkuDoesNotExist(): void
    {
        $controller = $this->makeController();
        $this->config->method('isLowStockWidgetEnabled')->willReturn(true);
        $this->request->method('getParam')->with('sku')->willReturn('MISSING-SKU');
        $this->productResource->method('getIdBySku')->with('MISSING-SKU')->willReturn(false);

        $this->jsonResult->expects(self::once())->method('setData')->with(['message' => null]);
        $this->productStockChecker->expects(self::never())->method('getQty');

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteReturnsNullMessageWhenAboveThreshold(): void
    {
        $controller = $this->makeController();
        $this->config->method('isLowStockWidgetEnabled')->willReturn(true);
        $this->config->method('getLowStockThreshold')->willReturn(5);
        $this->request->method('getParam')->with('sku')->willReturn('SKU-1');
        $this->productResource->method('getIdBySku')->with('SKU-1')->willReturn('42');
        $this->productStockChecker->method('getQty')->with(42)->willReturn(10.0);

        $this->jsonResult->expects(self::once())->method('setData')->with(['message' => null]);

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteReturnsNullMessageWhenOutOfStock(): void
    {
        $controller = $this->makeController();
        $this->config->method('isLowStockWidgetEnabled')->willReturn(true);
        $this->config->method('getLowStockThreshold')->willReturn(5);
        $this->request->method('getParam')->with('sku')->willReturn('SKU-1');
        $this->productResource->method('getIdBySku')->with('SKU-1')->willReturn('42');
        $this->productStockChecker->method('getQty')->with(42)->willReturn(0.0);

        $this->jsonResult->expects(self::once())->method('setData')->with(['message' => null]);

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteReturnsFormattedMessageWhenAtOrBelowThreshold(): void
    {
        $controller = $this->makeController();
        $this->config->method('isLowStockWidgetEnabled')->willReturn(true);
        $this->config->method('getLowStockThreshold')->willReturn(5);
        $this->config->method('getLowStockMessageTemplate')->willReturn('Only {qty} left in stock');
        $this->request->method('getParam')->with('sku')->willReturn('SKU-1');
        $this->productResource->method('getIdBySku')->with('SKU-1')->willReturn('42');
        $this->productStockChecker->method('getQty')->with(42)->willReturn(3.0);

        $this->jsonResult->expects(self::once())->method('setData')
            ->with(['message' => 'Only 3 left in stock']);

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExecuteTruncatesAnOverlongSku(): void
    {
        $controller = $this->makeController();
        $this->config->method('isLowStockWidgetEnabled')->willReturn(true);
        $this->request->method('getParam')->with('sku')->willReturn(str_repeat('x', 100));

        $this->productResource->expects(self::once())->method('getIdBySku')->with(str_repeat('x', 64))
            ->willReturn(false);

        $controller->execute();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCreateCsrfValidationExceptionReturnsNull(): void
    {
        $controller = $this->makeController();
        self::assertNull($controller->createCsrfValidationException($this->request));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testValidateForCsrfReturnsTrue(): void
    {
        $controller = $this->makeController();
        self::assertTrue($controller->validateForCsrf($this->request));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testEveryResponseIsMarkedPubliclyCacheableForAMinute(): void
    {
        $this->config->method('isLowStockWidgetEnabled')->willReturn(false);
        $headers = [];
        $this->jsonResult->method('setHeader')->willReturnCallback(
            function (string $name, string $value, bool $replace) use (&$headers) {
                $headers[$name] = [$value, $replace];
                return $this->jsonResult;
            }
        );

        $this->makeController()->execute();

        self::assertSame([
            'Cache-Control' => ['public, max-age=60, s-maxage=60', true],
            'Pragma' => ['cache', true],
        ], $headers);
    }
}
