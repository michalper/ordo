<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ReorderCycle;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Model\CustomerStoreResolver;
use Ordo\Automation\Model\ReorderCycle;
use Ordo\Automation\Model\SalesRepEmailContext;

/**
 * The reorder reminder email's variables, shared by the cron (Cron\SendReorderReminders) and the
 * admin's "send now" button (ReorderReminderSender), so both send the same email.
 *
 * The email names the product and links straight to its page, in the customer's own store view.
 * When the product has no page of its own to show - deleted, disabled, not in that website, or
 * not visible on its own (typically one size/colour of a configurable product, which is the SKU
 * that ends up on the order) - it falls back to the SKU and a store search for it, which is what
 * every reminder used before.
 */
class ReorderReminderTemplateVars
{
    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly StoreManagerInterface $storeManager,
        private readonly CustomerStoreResolver $customerStoreResolver,
        private readonly SalesRepEmailContext $salesRepEmailContext
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(ReorderCycle $cycle, CustomerInterface $customer): array
    {
        $sku = $cycle->getSku();
        $store = $this->storeManager->getStore($this->customerStoreResolver->resolveStoreId($customer));
        $product = $this->findShowableProduct($sku, (int) $store->getId(), (int) $store->getWebsiteId());

        return array_merge([
            'customer_name' => $customer->getFirstname(),
            // Kept for store-customized templates written against the old variables.
            'sku' => $sku,
            'product_name' => $product instanceof Product ? (string) $product->getName() : $sku,
            'product_url' => $product instanceof Product
                ? (string) $product->getProductUrl()
                : $this->searchUrl($store, $sku),
            'avg_interval_days' => $cycle->getAvgIntervalDays(),
        ], $this->salesRepEmailContext->getForLoadedCustomer($customer));
    }

    /**
     * Built from the store's base URL rather than $store->getUrl(): the admin's "send now"
     * button runs in the admin area, where getUrl() builds an admin URL.
     */
    private function searchUrl(StoreInterface $store, string $sku): string
    {
        return rtrim((string) $store->getBaseUrl(UrlInterface::URL_TYPE_LINK), '/')
            . '/catalogsearch/result/?' . http_build_query(['q' => $sku]);
    }

    private function findShowableProduct(string $sku, int $storeId, int $websiteId): ?Product
    {
        try {
            $product = $this->productRepository->get($sku, false, $storeId);
        } catch (NoSuchEntityException) {
            return null;
        }

        if (!$product instanceof Product
            || (int) $product->getStatus() !== Status::STATUS_ENABLED
            || !$product->isVisibleInSiteVisibility()
            || !$this->isInWebsite($product, $websiteId)
        ) {
            return null;
        }

        return $product;
    }

    private function isInWebsite(Product $product, int $websiteId): bool
    {
        foreach ($product->getWebsiteIds() as $id) {
            if (is_numeric($id) && (int) $id === $websiteId) {
                return true;
            }
        }

        return false;
    }
}
