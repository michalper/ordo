<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Email;

use Magento\Framework\Encryption\EncryptorInterface;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;

/**
 * The unsubscribe link of an email sent to a guest. Its token names the order the email was about,
 * not the address, so the address never shows up in a URL. Signed like UnsubscribeTokenManager's.
 */
class GuestUnsubscribe
{
    private const string PREFIX = 'order-';
    private const string DELIMITER = '.';

    public function __construct(
        private readonly EncryptorInterface $encryptor,
        private readonly EmailRecipientResolver $recipientResolver,
        private readonly GuestEmailConsent $guestEmailConsent,
        private readonly ConsentManager $consentManager
    ) {
    }

    public function generate(int $orderId): string
    {
        return self::PREFIX . $orderId . self::DELIMITER . $this->sign($orderId);
    }

    public function isValid(string $token): bool
    {
        return $this->resolve($token) !== null;
    }

    /**
     * @return bool false when the link is not valid or its order no longer exists
     */
    public function unsubscribe(string $token): bool
    {
        $orderId = $this->resolve($token);
        $recipient = $orderId === null ? null : $this->recipientResolver->forGuestOrder($orderId);
        if (!$recipient instanceof EmailRecipient) {
            return false;
        }

        if ($recipient->customerId !== null) {
            $this->consentManager->setConsent(
                $recipient->customerId,
                ConsentChannel::Email,
                false,
                'unsubscribe_link'
            );
        } else {
            $this->guestEmailConsent->withdraw($recipient->email, (int) $recipient->storeId);
        }

        return true;
    }

    private function resolve(string $token): ?int
    {
        if (preg_match('/^order-(\d+)\.(.+)$/D', $token, $parts) !== 1) {
            return null;
        }

        $orderId = (int) $parts[1];

        return hash_equals($this->sign($orderId), $parts[2]) ? $orderId : null;
    }

    private function sign(int $orderId): string
    {
        return $this->encryptor->hash('guest-unsubscribe|' . $orderId);
    }
}
