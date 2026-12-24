<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\AbandonedCart;

use Magento\Directory\Model\CurrencyFactory;
use Magento\Framework\App\Area;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The SMS for a cart whose reminder email was not opened: in the language of the cart's store
 * view, with the amount in the cart's currency and the same link as in the email.
 */
class FallbackSmsText
{
    public function __construct(
        private readonly Emulation $emulation,
        private readonly StoreManagerInterface $storeManager,
        private readonly CurrencyFactory $currencyFactory,
        private readonly CartRestoreToken $cartRestoreToken
    ) {
    }

    public function build(int $quoteId, int $storeId, float $subtotal, string $currencyCode): string
    {
        $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            return (string) __(
                'You left something in your cart (%1). Complete your order: %2',
                $this->currencyFactory->create(['data' => ['currency_code' => $currencyCode]])->formatTxt($subtotal),
                $this->cartRestoreToken->restoreUrl($quoteId, $this->storeManager->getStore($storeId))
            );
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }
}
