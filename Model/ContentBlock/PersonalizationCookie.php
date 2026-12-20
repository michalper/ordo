<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\ContentBlock;

use Magento\Framework\Stdlib\Cookie\CookieMetadata;
use Magento\Framework\Stdlib\Cookie\PublicCookieMetadata;
use Magento\Framework\Stdlib\CookieManagerInterface;

/**
 * A script-readable "a customer is logged in on this browser" flag. Magento's own login state
 * is not readable from JavaScript on a cached page (the session and X-Magento-Vary cookies are
 * HttpOnly), and personalized content blocks must not cost a guest any extra request - so
 * content-block-personalize.js fetches the personalized variant only when this cookie is set.
 *
 * Set on customer_login, deleted on customer_logout. A session that expires without a logout
 * leaves it behind: the endpoint then answers logged_in=false and the script deletes it, so a
 * stale flag costs at most one request.
 */
class PersonalizationCookie
{
    public const string NAME = 'ordo_logged_in';

    public function __construct(private readonly CookieManagerInterface $cookieManager)
    {
    }

    public function set(): void
    {
        // Plain value objects: CookieMetadataFactory only wraps `new` through the object manager.
        $metadata = (new PublicCookieMetadata())
            ->setPath('/')
            ->setHttpOnly(false)
            ->setSameSite('Lax');

        $this->cookieManager->setPublicCookie(self::NAME, '1', $metadata);
    }

    public function delete(): void
    {
        $this->cookieManager->deleteCookie(self::NAME, (new CookieMetadata())->setPath('/'));
    }
}
