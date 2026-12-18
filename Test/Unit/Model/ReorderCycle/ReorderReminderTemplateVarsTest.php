<?php
declare(strict_types=1);

namespace Ordo\Automation\Test\Unit\Model\ReorderCycle;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\CustomerStoreResolver;
use Ordo\Automation\Model\ReorderCycle;
use Ordo\Automation\Model\ReorderCycle\ReorderReminderTemplateVars;
use Ordo\Automation\Model\SalesRepEmailContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReorderReminderTemplateVarsTest extends TestCase
{
    private const string SEARCH_URL = 'https://shop.example/de/catalogsearch/result/?q=24-MB01';

    public function testNamesTheProductAndLinksToItsPageInTheCustomersStoreView(): void
    {
        $product = $this->product(name: 'Joust Reisetasche');
        $repository = $this->createMock(ProductRepositoryInterface::class);
        $repository->expects(self::once())->method('get')->with('24-MB01', false, 2)->willReturn($product);

        $vars = $this->templateVars($repository)->build($this->cycle(), $this->customer());

        self::assertSame([
            'customer_name' => 'Jan',
            'sku' => '24-MB01',
            'product_name' => 'Joust Reisetasche',
            'product_url' => 'https://shop.example/de/joust-duffle-bag.html',
            'avg_interval_days' => 30,
            'sales_rep_name' => 'Anna',
        ], $vars);
    }

    /**
     * @return array<string, array{int, int, list<int>}>
     */
    public static function unshowableProductProvider(): array
    {
        return [
            'disabled' => [Status::STATUS_DISABLED, 4, [2]],
            'not visible on its own (a configurable product\'s variant)' => [Status::STATUS_ENABLED, 1, [2]],
            'not in the customer\'s website' => [Status::STATUS_ENABLED, 4, [1]],
        ];
    }

    /**
     * @param list<int> $websiteIds
     */
    #[DataProvider('unshowableProductProvider')]
    public function testFallsBackToTheSkuAndASearchWhenTheProductHasNoPageToShow(
        int $status,
        int $visibility,
        array $websiteIds
    ): void {
        $product = $this->product(name: 'Joust Reisetasche', status: $status, visibility: $visibility, websiteIds: $websiteIds);
        $repository = $this->createStub(ProductRepositoryInterface::class);
        $repository->method('get')->willReturn($product);

        $vars = $this->templateVars($repository)->build($this->cycle(), $this->customer());

        self::assertSame('24-MB01', $vars['product_name']);
        self::assertSame(self::SEARCH_URL, $vars['product_url']);
    }

    public function testFallsBackToTheSkuAndASearchWhenTheProductNoLongerExists(): void
    {
        $repository = $this->createStub(ProductRepositoryInterface::class);
        $repository->method('get')->willThrowException(new NoSuchEntityException());

        $vars = $this->templateVars($repository)->build($this->cycle(), $this->customer());

        self::assertSame('24-MB01', $vars['product_name']);
        self::assertSame(self::SEARCH_URL, $vars['product_url']);
    }

    private function templateVars(ProductRepositoryInterface $repository): ReorderReminderTemplateVars
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(2);
        $store->method('getWebsiteId')->willReturn(2);
        // The store's own (storefront) base URL, never an admin URL - see searchUrl().
        $store->method('getBaseUrl')->willReturnMap([[UrlInterface::URL_TYPE_LINK, null, 'https://shop.example/de/']]);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturnMap([[2, $store]]);

        $storeResolver = $this->createStub(CustomerStoreResolver::class);
        $storeResolver->method('resolveStoreId')->willReturn(2);

        $salesRep = $this->createStub(SalesRepEmailContext::class);
        $salesRep->method('getForLoadedCustomer')->willReturn(['sales_rep_name' => 'Anna']);

        return new ReorderReminderTemplateVars($repository, $storeManager, $storeResolver, $salesRep);
    }

    /**
     * @param list<int> $websiteIds
     */
    private function product(
        string $name,
        int $status = Status::STATUS_ENABLED,
        int $visibility = 4,
        array $websiteIds = [1, 2]
    ): Product {
        $product = $this->createStub(Product::class);
        $product->method('getName')->willReturn($name);
        $product->method('getStatus')->willReturn((string) $status);
        $product->method('isVisibleInSiteVisibility')->willReturn($visibility !== 1);
        $product->method('getWebsiteIds')->willReturn(array_map('strval', $websiteIds));
        $product->method('getProductUrl')->willReturn('https://shop.example/de/joust-duffle-bag.html');

        return $product;
    }

    private function cycle(): ReorderCycle
    {
        $cycle = $this->createStub(ReorderCycle::class);
        $cycle->method('getSku')->willReturn('24-MB01');
        $cycle->method('getAvgIntervalDays')->willReturn(30);

        return $cycle;
    }

    private function customer(): CustomerInterface
    {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getFirstname')->willReturn('Jan');

        return $customer;
    }
}
