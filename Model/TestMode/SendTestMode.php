<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\TestMode;

use Ordo\Automation\Helper\Config;
use Psr\Log\LoggerInterface;

/**
 * Send test mode, for a staging or test copy of a live store: no message reaches a real
 * customer. Emails are delivered to one test address instead, and messages on every other
 * channel (SMS, RCS, WhatsApp, push) are not sent at all, only logged. See
 * Plugin\TestMode\SuppressOutboundSendPlugin for where the non-email channels are stopped.
 */
class SendTestMode
{
    public const string SUPPRESSED_PROVIDER_ID_PREFIX = 'test-mode-';

    public function __construct(
        private readonly Config $config,
        private readonly LoggerInterface $logger
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->config->isSendTestModeEnabled();
    }

    /**
     * @return string|null where this email really goes: the customer's own address normally, the
     *     test address in test mode - or null in test mode with no test address set, meaning
     *     "don't send it at all".
     */
    public function emailRecipient(string $customerAddress): ?string
    {
        if (!$this->isEnabled()) {
            return $customerAddress;
        }

        $testRecipient = $this->config->getSendTestModeEmailRecipient();
        $this->logger->info(sprintf(
            'Ordo_Automation: test mode - email for %s %s.',
            $customerAddress,
            $testRecipient === '' ? 'not sent (no test address set)' : 'sent to the test address instead'
        ));

        return $testRecipient === '' ? null : $testRecipient;
    }

    /**
     * Logs a message that test mode stopped and returns a stand-in provider message id, so the
     * caller records it the same way as a real send.
     */
    public function suppress(string $channel, string $recipient): string
    {
        $this->logger->info(sprintf(
            'Ordo_Automation: test mode - %s message to %s not sent.',
            $channel,
            $recipient
        ));

        return self::SUPPRESSED_PROVIDER_ID_PREFIX . bin2hex(random_bytes(8));
    }
}
