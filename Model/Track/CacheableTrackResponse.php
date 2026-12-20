<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Track;

use Magento\Framework\Controller\Result\Json;

/**
 * Marks a storefront widget response (Controller\Track\LowStock, Controller\Track\SocialProof) as
 * publicly cacheable for a minute. Their answer depends only on the SKU in the URL and store
 * config - nothing about the visitor - so Varnish or Magento's built-in page cache can serve
 * repeat requests for the same product without PHP. s-maxage is what both caches read; the
 * session cookie Magento starts on every frontend request is dropped from the cached copy by
 * both (Magento's VCL unsets Set-Cookie on cacheable responses, the built-in cache removes it
 * before saving), and neither response reads the session.
 */
class CacheableTrackResponse
{
    public const int MAX_AGE_SECONDS = 60;

    public function markPublic(Json $result): Json
    {
        $result->setHeader(
            'Cache-Control',
            sprintf('public, max-age=%1$d, s-maxage=%1$d', self::MAX_AGE_SECONDS),
            true
        );
        $result->setHeader('Pragma', 'cache', true);

        return $result;
    }
}
