<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\AbandonedCart;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\StoreInterface;

/**
 * The signed "return to your cart" link in the abandoned cart email, so the cart comes back even
 * when the email is opened in another browser or on another device (Controller\Cart\Restore).
 *
 * Same stateless shape as Model\Email\UnsubscribeTokenManager (see ADR 0058): the quote id and an
 * expiry travel in plaintext, signed with this installation's own crypt key, so nothing needs
 * storing and nobody can forge a link to a different cart or extend one past its expiry.
 * Shape: "<quoteId>.<expiresAt>.<signature>".
 */
class CartRestoreToken
{
    public const int VALID_DAYS = 30;

    private const string DELIMITER = '.';

    public function __construct(
        private readonly EncryptorInterface $encryptor
    ) {
    }

    /**
     * The link itself, on the cart's own store view. Built from the store's base URL rather than
     * $store->getUrl(), which in the admin area builds an admin URL.
     */
    public function restoreUrl(int $quoteId, StoreInterface $store): string
    {
        return rtrim((string) $store->getBaseUrl(UrlInterface::URL_TYPE_LINK), '/')
            . '/ordo/cart/restore/?' . http_build_query(['token' => $this->generate($quoteId)]);
    }

    public function generate(int $quoteId, ?int $now = null): string
    {
        $expiresAt = ($now ?? time()) + self::VALID_DAYS * 86400;

        return $quoteId . self::DELIMITER . $expiresAt . self::DELIMITER . $this->sign($quoteId, $expiresAt);
    }

    /**
     * The quote id, or null for anything malformed, tampered with or expired - one failure shape
     * for all three, so a forged token can't be told apart from an old one.
     */
    public function resolve(string $token, ?int $now = null): ?int
    {
        $parts = explode(self::DELIMITER, $token);
        if (count($parts) !== 3 || !ctype_digit($parts[0]) || !ctype_digit($parts[1])) {
            return null;
        }

        [$quoteIdPart, $expiresAtPart, $signature] = $parts;
        $quoteId = (int) $quoteIdPart;
        $expiresAt = (int) $expiresAtPart;
        if (!hash_equals($this->sign($quoteId, $expiresAt), $signature) || $expiresAt < ($now ?? time())) {
            return null;
        }

        return $quoteId;
    }

    private function sign(int $quoteId, int $expiresAt): string
    {
        return $this->encryptor->hash('cart-restore|' . $quoteId . '|' . $expiresAt);
    }
}
