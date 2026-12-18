<?php
declare(strict_types=1);

namespace Ordo\Automation\Plugin\TestMode;

use Ordo\Automation\Model\Push\PushSender;
use Ordo\Automation\Model\PushSubscription;
use Ordo\Automation\Model\TestMode\SendTestMode;
use Ordo\Automation\Model\Twilio\AbstractTwilioMessageSender;
use Ordo\Automation\Model\WhatsApp\WhatsAppSender;

/**
 * Stops every non-email message at the lowest level, right before it would leave the store,
 * while send test mode is on - see Model\TestMode\SendTestMode. Sitting on the provider senders
 * themselves (not on each campaign action, cron and admin screen that calls them) means no send
 * path can be missed.
 */
class SuppressOutboundSendPlugin
{
    public function __construct(
        private readonly SendTestMode $sendTestMode
    ) {
    }

    /**
     * One send() for three senders: SMS/RCS (the shared Twilio base class), WhatsApp templates
     * and Web Push. Each one's first argument is who the message goes to.
     *
     * @return mixed the stand-in provider id for SMS/RCS/WhatsApp, null for push (void)
     */
    public function aroundSend(
        AbstractTwilioMessageSender|WhatsAppSender|PushSender $subject,
        callable $proceed,
        mixed ...$arguments
    ): mixed {
        if (!$this->sendTestMode->isEnabled()) {
            return $proceed(...$arguments);
        }

        if ($subject instanceof PushSender) {
            $subscription = $arguments[0];
            $this->sendTestMode->suppress(
                'push',
                $subscription instanceof PushSubscription ? $subscription->getEndpoint() : ''
            );

            return null;
        }

        $channel = $subject instanceof WhatsAppSender ? 'WhatsApp' : 'SMS/RCS';

        $recipient = $arguments[0] ?? '';

        return $this->sendTestMode->suppress($channel, is_string($recipient) ? $recipient : '');
    }

    public function aroundSendFreeform(
        WhatsAppSender $subject,
        callable $proceed,
        string $toPhone,
        string $message
    ): string {
        if (!$this->sendTestMode->isEnabled()) {
            $providerMessageId = $proceed($toPhone, $message);

            return is_string($providerMessageId) ? $providerMessageId : '';
        }

        return $this->sendTestMode->suppress('WhatsApp', $toPhone);
    }
}
