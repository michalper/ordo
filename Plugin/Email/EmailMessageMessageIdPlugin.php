<?php
declare(strict_types=1);

namespace Ordo\Automation\Plugin\Email;

use Magento\Framework\Mail\EmailMessage;
use Magento\Framework\Mail\EmailMessageInterface;
use Magento\Framework\Mail\EmailMessageInterfaceFactory;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Email\PendingMessageIdHolder;

/**
 * TransportBuilder::getTransport() builds its message through this factory internally with no
 * public seam of its own to reach the built message (no getMessage(), prepareMessage() is
 * protected — see this feature's own commit message for the full investigation), so this plugin
 * on the factory itself is the only reachable interception point. EmailMessage (unlike
 * TransportBuilder) DOES publicly expose the underlying Symfony message via getSymfonyMessage(),
 * which is what actually lets a Message-ID header be set at all.
 *
 * Sets nothing when PendingMessageIdHolder has no id queued (every campaign action other than
 * send_email, and any other TransportBuilder-based email in this Magento install, e.g. order
 * confirmation emails) — this plugin is a no-op for those.
 *
 * With SendGrid's webhook configured, the same id also travels as one of SendGrid's own "unique
 * arguments": SendGrid repeats those in every event, while opens, clicks, unsubscribes and spam
 * reports come without the Message-ID. SendGrid removes the header before delivery.
 */
class EmailMessageMessageIdPlugin
{
    public const string SENDGRID_ARGUMENT = 'ordo_message_id';

    public function __construct(
        private readonly PendingMessageIdHolder $pendingMessageIdHolder,
        private readonly Config $config
    ) {
    }

    public function afterCreate(
        EmailMessageInterfaceFactory $subject,
        EmailMessageInterface $result
    ): EmailMessageInterface {
        $messageId = $this->pendingMessageIdHolder->consume();
        if ($messageId === null || !$result instanceof EmailMessage) {
            return $result;
        }

        $headers = $result->getSymfonyMessage()->getHeaders();
        $headers->addIdHeader('Message-ID', $messageId);
        if ($this->config->getSendGridWebhookVerificationKey() !== '') {
            $headers->addTextHeader('X-SMTPAPI', (string) json_encode(
                ['unique_args' => [self::SENDGRID_ARGUMENT => "<{$messageId}>"]]
            ));
        }

        return $result;
    }
}
