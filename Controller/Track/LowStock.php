<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Track;

use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Track\CacheableTrackResponse;
use Ordo\Automation\Model\Track\ProductStockChecker;

/**
 * Public, unauthenticated endpoint - called by window.ordoRenderLowStock(sku, containerSelector)
 * (view/frontend/web/js/tracker.js), same theme-integration shape as
 * window.ordoRenderSocialProof(sku, containerSelector): Ordo doesn't inject anything into
 * catalog_product_view.xml itself, the theme calls this with the product it already knows and a
 * container it has placed in its own markup.
 *
 * The message is formatted here, server-side, same reasoning Controller\Track\SocialProof's own
 * docblock already gives: Helper\Config::getLowStockMessageTemplate() is ordinary per-store
 * admin-authored config text, and whether the qty even clears the configured threshold is a
 * decision that belongs with that same config, not duplicated into the frontend.
 *
 * The answer depends only on the SKU (and store config), so it is sent as publicly cacheable for
 * a minute (CacheableTrackResponse): Varnish or the built-in page cache answers repeat requests
 * for a popular product instead of PHP.
 */
class LowStock extends Action implements HttpGetActionInterface, CsrfAwareActionInterface
{
    private const int MAX_SKU_LENGTH = 64;

    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly ProductResource $productResource,
        private readonly ProductStockChecker $productStockChecker,
        private readonly Config $config,
        private readonly CacheableTrackResponse $cacheableTrackResponse
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $result = $this->cacheableTrackResponse->markPublic($this->resultJsonFactory->create());

        if (!$this->config->isLowStockWidgetEnabled()) {
            return $result->setData(['message' => null]);
        }

        $sku = $this->getRequest()->getParam('sku');
        $sku = is_scalar($sku) ? substr((string) $sku, 0, self::MAX_SKU_LENGTH) : '';
        if ($sku === '') {
            return $result->setData(['message' => null]);
        }

        // Just the id - a full product load (EAV, media, tier prices, stock) only to read it back
        // was most of this endpoint's cost.
        $productId = (int) $this->productResource->getIdBySku($sku);
        if ($productId === 0) {
            return $result->setData(['message' => null]);
        }

        $qty = $this->productStockChecker->getQty($productId);
        if ($qty === null || $qty <= 0 || $qty > $this->config->getLowStockThreshold()) {
            return $result->setData(['message' => null]);
        }

        $message = str_replace('{qty}', (string) (int) $qty, $this->config->getLowStockMessageTemplate());

        return $result->setData(['message' => $message]);
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
