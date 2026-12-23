<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Email;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Rewrites the HTML of an outgoing email so that the store itself sees when it is opened and which
 * links are clicked (docs/adr/0162). Every link goes through Controller\Email\Click, and a 1x1 image
 * is loaded from Controller\Email\Open.
 *
 * The target of a link is signed with this installation's own key, like
 * UnsubscribeTokenManager does, so the click address can't be used to send people to any other
 * site. The message id needs no signature: it is random and only its recipient has it.
 */
class TrackedLinkBuilder
{
    public const string PARAM_MESSAGE = 'm';
    public const string PARAM_URL = 'u';
    public const string PARAM_SIGNATURE = 's';

    private const string CLICK_PATH = '/ordo/email/click?';
    private const string OPEN_PATH = '/ordo/email/open?';
    private const string UNSUBSCRIBE_PATH = '/ordo/email/unsubscribe/';
    /** ordo_message_log_event.url holds no more. */
    private const int MAX_URL_LENGTH = 1024;

    public function __construct(
        private readonly EncryptorInterface $encryptor,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    public function addTracking(string $html, string $messageId, ?int $storeId): string
    {
        $baseUrl = rtrim((string) $this->storeManager->getStore($storeId)->getBaseUrl(), '/');

        $tracked = preg_replace_callback(
            '~(<a\b[^>]*?\shref\s*=\s*)(["\'])(https?://.*?)\2~is',
            function (array $match) use ($baseUrl, $messageId): string {
                // No Magento core alternative decodes an HTML attribute.
                // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged
                $url = html_entity_decode($match[3], ENT_QUOTES | ENT_HTML5);
                if (mb_strlen($url) > self::MAX_URL_LENGTH || str_contains($url, self::UNSUBSCRIBE_PATH)) {
                    return $match[0];
                }

                return $match[1] . $match[2] . $this->attribute($baseUrl . self::CLICK_PATH, [
                    self::PARAM_MESSAGE => $messageId,
                    self::PARAM_URL => $url,
                    self::PARAM_SIGNATURE => $this->sign($messageId, $url),
                ]) . $match[2];
            },
            $html
        );
        // null when the HTML is too much for the regular expression: better untracked than broken.
        $tracked ??= $html;

        $image = '<img src="' . $this->attribute($baseUrl . self::OPEN_PATH, [self::PARAM_MESSAGE => $messageId])
            . '" width="1" height="1" alt="" style="border:0"/>';
        $bodyEnd = strripos($tracked, '</body>');

        return $bodyEnd === false ? $tracked . $image : substr_replace($tracked, $image, $bodyEnd, 0);
    }

    public function isValid(string $messageId, string $url, string $signature): bool
    {
        return hash_equals($this->sign($messageId, $url), $signature);
    }

    /**
     * @param array<string, string> $params
     */
    private function attribute(string $address, array $params): string
    {
        // Everything else that HTML would need escaped is percent-encoded already.
        return $address . http_build_query($params, '', '&amp;');
    }

    private function sign(string $messageId, string $url): string
    {
        return $this->encryptor->hash('email-click|' . $messageId . '|' . $url);
    }
}
