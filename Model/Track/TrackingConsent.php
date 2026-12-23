<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Track;

use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Config\Source\CookieConsentMode;

/**
 * Whether this visitor allowed on-site tracking (docs/adr/0163). Both Magento's cookie notice and
 * other cookie tools keep the answer in a cookie, so consent is "this cookie exists and contains
 * this text". view/frontend/web/js/tracker.js makes the same check in the browser with the values
 * from here; this class makes it for what the server saves by itself.
 */
class TrackingConsent
{
    /** Magento\Cookie\Helper\Cookie::IS_USER_ALLOWED_SAVE_COOKIE */
    private const string MAGENTO_COOKIE = 'user_allowed_save_cookie';

    public function __construct(
        private readonly Config $config,
        private readonly CookieManagerInterface $cookieManager,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    public function isRequired(): bool
    {
        return $this->config->getCookieConsentMode() !== CookieConsentMode::NONE;
    }

    public function getCookieName(): string
    {
        return $this->isMagentoNotice() ? self::MAGENTO_COOKIE : $this->config->getCookieConsentName();
    }

    /**
     * Magento's cookie lists the websites the visitor accepted cookies on, e.g. {"1":1,"2":1}.
     */
    public function getExpectedText(): string
    {
        return $this->isMagentoNotice()
            ? sprintf('"%d":1', $this->storeManager->getStore()->getWebsiteId())
            : $this->config->getCookieConsentText();
    }

    public function isGiven(): bool
    {
        if (!$this->isRequired()) {
            return true;
        }

        // PHP turns these characters into "_" in the names of the cookies it receives.
        $value = $this->cookieManager->getCookie(strtr($this->getCookieName(), '. ', '__'));

        return is_string($value) && $value !== '' && str_contains($value, $this->getExpectedText());
    }

    private function isMagentoNotice(): bool
    {
        return $this->config->getCookieConsentMode() === CookieConsentMode::MAGENTO;
    }
}
