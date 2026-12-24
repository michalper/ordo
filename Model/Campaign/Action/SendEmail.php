<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Campaign\Action;

use Magento\Framework\App\Area;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Translate\Inline\StateInterface;
use Magento\Store\Model\StoreManagerInterface;
use Ordo\Automation\Api\Campaign\ActionInterface;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Campaign\ConsentTopicOptions;
use Ordo\Automation\Model\Campaign\FrequencyCapGate;
use Ordo\Automation\Model\Campaign\MessageSendRetryQueue;
use Ordo\Automation\Model\Campaign\OptionSourceFlattener;
use Ordo\Automation\Model\Campaign\OrderContext;
use Ordo\Automation\Model\Campaign\QuietHoursGate;
use Ordo\Automation\Model\Campaign\SendTimeOptimizationGate;
use Ordo\Automation\Model\Config\Source\EmailTemplateOptions;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\ConsentTopic;
use Ordo\Automation\Model\Email\EmailRecipient;
use Ordo\Automation\Model\Email\EmailRecipientResolver;
use Ordo\Automation\Model\Email\GuestEmailConsent;
use Ordo\Automation\Model\Email\MessageIdGenerator;
use Ordo\Automation\Model\Email\PendingMessageIdHolder;
use Ordo\Automation\Model\Email\PendingUnsubscribeHeaderHolder;
use Ordo\Automation\Model\Email\UnsubscribeContext;
use Ordo\Automation\Model\Sms\MessageLogWriter;
use Ordo\Automation\Model\TestMode\SendTestMode;
use Psr\Log\LoggerInterface;

/**
 * Params: {"template": "ordo_campaign_generic", "message": "optional static text", "topic":
 * "promotional"|"account_updates" (optional, defaults to "promotional")}.
 * Context must include "customer_id" (email resolved via CustomerRepositoryInterface).
 * Every scalar value in $context becomes a template variable, so "send_email" after a
 * "generate_coupon" action on the same campaign can render {{var coupon_code}} for free.
 *
 * Checks ConsentManager::hasTopicConsent() before sending anything — an explicit email opt-out,
 * at either the channel level or this send's own topic (see ConsentTopic), silently skips this
 * action (not an error; skipping is the intended behavior). Also checks FrequencyCapGate::
 * allows() (opt-in, cross-channel) right after — a customer over the configured contact-volume
 * cap is skipped and recorded as suppressed, not sent.
 *
 * "use_optimal_send_time" (bool, default false) in `params` opts this specific action into
 * SendTimeOptimizationGate — deferring to the customer's own historically-best email open/click
 * hour instead of sending right now. Checked before QuietHoursGate (see that gate's own docblock
 * for how a resumed attempt avoids deferring toward the optimal hour a second time).
 *
 * Writes to the same channel-generic ordo_message_log SendSms already writes to (see that
 * table's own db_schema.xml comment) — a per-send Message-ID header is queued via
 * PendingMessageIdHolder just before getTransport() (Plugin\Email\EmailMessageMessageIdPlugin
 * actually sets it on the message TransportBuilder builds internally), then stored as
 * provider_message_id, so Controller\Email\StatusCallback's SendGrid Event Webhook can correlate
 * a later delivery-status event back to this exact send, the same role Twilio's message Sid
 * plays for send_sms. MessageLogWriter itself is namespaced under Model\Sms only because it was
 * written first — it is already channel-generic, hence reused here as-is rather than duplicated
 * or relocated.
 *
 * Also the one place a no-login one-click unsubscribe link is attached to an outgoing email -
 * UnsubscribeContext builds the signed URL (Model\Email\UnsubscribeTokenManager) and hands it
 * into templateVars as "unsubscribe_url" (so a template can render a visible footer link) and
 * into PendingUnsubscribeHeaderHolder (so Plugin\Email\EmailMessageUnsubscribeHeaderPlugin can
 * set the actual List-Unsubscribe/List-Unsubscribe-Post headers) - see
 * docs/adr/0058-email-one-click-unsubscribe.md for why this is scoped to send_email only, not
 * every TransportBuilder-based email this module sends.
 */
class SendEmail implements ActionInterface
{
    private const string CHANNEL = 'email';
    private const string ACTION_TYPE = 'send_email';
    private const string XML_PATH_EMAIL_SENDER = 'general';

    public function __construct(
        private readonly EmailRecipientResolver $emailRecipientResolver,
        private readonly TransportBuilder $transportBuilder,
        private readonly StoreManagerInterface $storeManager,
        private readonly StateInterface $inlineTranslation,
        private readonly ConsentManager $consentManager,
        private readonly SendTimeOptimizationGate $sendTimeOptimizationGate,
        private readonly QuietHoursGate $quietHoursGate,
        private readonly FrequencyCapGate $frequencyCapGate,
        private readonly MessageIdGenerator $messageIdGenerator,
        private readonly PendingMessageIdHolder $pendingMessageIdHolder,
        private readonly MessageLogWriter $messageLogWriter,
        private readonly SendRetrier $sendRetrier,
        private readonly MessageSendRetryQueue $messageSendRetryQueue,
        private readonly LoggerInterface $logger,
        private readonly GuestEmailConsent $guestEmailConsent,
        private readonly EmailTemplateOptions $emailTemplateOptions,
        private readonly UnsubscribeContext $unsubscribeContext,
        private readonly PendingUnsubscribeHeaderHolder $pendingUnsubscribeHeaderHolder,
        private readonly Config $config,
        private readonly SendTestMode $sendTestMode
    ) {
    }

    public function execute(array &$context, array $params): void
    {
        $customerId = (int) ($context['customer_id'] ?? 0);
        $templateIdentifier = (string) ($params['template'] ?? '');
        $campaignId = isset($context['campaign_id']) ? (int) $context['campaign_id'] : null;
        $variant = isset($context['ordo_split_variant']) ? (string) $context['ordo_split_variant'] : null;
        $triggerOrderId = isset($context['order_id']) ? (int) $context['order_id'] : null;

        // An order placed without an account: the order says who to write to.
        $guestOrderId = ($context[OrderContext::IS_GUEST] ?? false) === true ? (int) $triggerOrderId : 0;

        if (($customerId <= 0 && $guestOrderId <= 0) || $templateIdentifier === '') {
            $this->logger->error(
                'Ordo_Automation: send_email action is missing customer_id in context or "template" in params.'
            );
            return;
        }

        // Loaded here, before the consent check below, so a withdrawn-consent skip can still
        // record the real email address on its recordOptedOut() row (same reasoning
        // AbstractPhoneMessageAction::execute() already has for resolving $phone eagerly) -
        // without this, every opted-out send_email row would carry no address at all, making the
        // admin message-log grid useless for seeing who was actually skipped.
        $recipient = $customerId > 0
            ? $this->emailRecipientResolver->forCustomer($customerId)
            : $this->emailRecipientResolver->forGuestOrder($guestOrderId);
        if (!$recipient instanceof EmailRecipient) {
            return;
        }

        $storeId = $recipient->storeId;
        if (!$this->config->isEmailEnabled($storeId)) {
            $this->logger->debug('Ordo_Automation: send_email action skipped, email sending is disabled in config.');
            return;
        }

        if (!$this->hasConsent($recipient, ConsentTopic::fromParams($params))) {
            $this->logger->info(sprintf(
                'Ordo_Automation: send_email action skipped for %s, email consent withdrawn.',
                $this->describe($recipient)
            ));
            $this->messageLogWriter->recordOptedOut(
                self::CHANNEL,
                $recipient->customerId,
                $recipient->email,
                $campaignId,
                $variant
            );
            return;
        }

        $actionId = (int) ($context['ordo_action_id'] ?? 0);
        $useOptimalSendTime = (bool) ($params['use_optimal_send_time'] ?? false);
        // A guest has no history to learn the best hour from.
        if ($recipient->customerId !== null && !$this->sendTimeOptimizationGate->allows(
            $recipient->customerId,
            $campaignId ?? 0,
            $actionId,
            $context,
            $useOptimalSendTime
        )) {
            return;
        }

        // No customer 0 exists, so a guest's quiet hours follow the time zone of the store.
        if (!$this->quietHoursGate->allows(
            (int) $recipient->customerId,
            $campaignId ?? 0,
            $actionId,
            $context,
            $storeId
        )) {
            return;
        }

        if (!$this->frequencyCapGate->allows(
            $recipient->customerId,
            self::CHANNEL,
            $recipient->customerId === null ? $recipient->email : '',
            'send_email',
            $campaignId,
            $variant,
            $storeId
        )) {
            return;
        }

        // The customer's own store, not Magento's ambient "current store" - in a cron/CLI
        // dispatch context (which this always is, see ADR 0001) that ambient store is whatever
        // happens to be first/default, wrong for any customer not actually on that store.
        // getStore() falls back to the current store if the resolved id is null, same as before.
        $store = $this->storeManager->getStore($storeId);
        $unsubscribeContext = $recipient->customerId === null
            ? $this->unsubscribeContext->getForGuestOrder($recipient->orderId, $store)
            : $this->unsubscribeContext->getForCustomer($recipient->customerId, $store);
        $templateVars = array_merge(
            array_filter($context, is_scalar(...)),
            [
                'customer_name' => $recipient->name,
                'message' => (string) ($params['message'] ?? ''),
                'store' => $store,
            ],
            $unsubscribeContext
        );

        $this->inlineTranslation->suspend();

        $messageId = $this->messageIdGenerator->generate();

        $address = $this->sendTestMode->emailRecipient($recipient->email);

        try {
            // Only the actual network send is retried, not building the transport - a transient
            // SMTP/relay hiccup is exactly the kind of failure that previously dropped this
            // message permanently on its first attempt (see SendRetrier's own docblock).
            $this->sendRetrier->attempt(function () use (
                $templateIdentifier,
                $store,
                $templateVars,
                $recipient,
                $address,
                $messageId,
                $unsubscribeContext
            ) {
                if ($address === null) {
                    return;
                }

                // For every attempt: building the email uses these up.
                $this->pendingMessageIdHolder->set($messageId, (int) $store->getId());
                $this->pendingUnsubscribeHeaderHolder->set($unsubscribeContext['unsubscribe_url']);
                $transport = $this->transportBuilder
                    ->setTemplateIdentifier($templateIdentifier)
                    ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $store->getId()])
                    ->setTemplateVars($templateVars)
                    ->setFromByScope(self::XML_PATH_EMAIL_SENDER, $store->getId())
                    ->addTo($address, $recipient->name)
                    ->getTransport();

                $transport->sendMessage();
            }, channel: self::CHANNEL);
            $this->messageLogWriter->recordSent(
                self::CHANNEL,
                $recipient->customerId,
                $recipient->email,
                '<' . $messageId . '>',
                $campaignId,
                $variant,
                $triggerOrderId
            );
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                'Ordo_Automation: campaign send_email action failed for %s: %s',
                $this->describe($recipient),
                $e->getMessage()
            ));
            $this->messageLogWriter->recordFailed(
                self::CHANNEL,
                $recipient->customerId,
                $recipient->email,
                $campaignId,
                $variant
            );

            // Rethrows on a retry attempt instead of enqueuing again - see
            // MessageSendRetryQueue::enqueueOrRethrow()/RETRY_CONTEXT_FLAG.
            $this->messageSendRetryQueue->enqueueOrRethrow(self::ACTION_TYPE, $context, $params, $e);
        } finally {
            $this->pendingMessageIdHolder->consume();
            $this->pendingUnsubscribeHeaderHolder->consume();
            $this->inlineTranslation->resume();
        }
    }

    private function hasConsent(EmailRecipient $recipient, ConsentTopic $topic): bool
    {
        return $recipient->customerId === null
            ? $this->guestEmailConsent->allows($recipient->email, (int) $recipient->storeId, $topic)
            : $this->consentManager->hasTopicConsent($recipient->customerId, ConsentChannel::Email, $topic);
    }

    private function describe(EmailRecipient $recipient): string
    {
        return $recipient->customerId === null
            ? 'guest order #' . $recipient->orderId
            : 'customer #' . $recipient->customerId;
    }

    public function getParamFields(): array
    {
        return [
            [
                'name' => 'template',
                'label' => (string) __('Email template'),
                'options' => OptionSourceFlattener::toMap($this->emailTemplateOptions),
            ],
            ['name' => 'message', 'label' => (string) __('Message')],
            [
                'name' => 'use_optimal_send_time',
                'label' => (string) __('Send at customer\'s optimal time'),
                'options' => [
                    '' => (string) __('No - send immediately'),
                    'true' => (string) __('Yes - at the hour this customer usually opens messages'),
                ],
            ],
            ConsentTopicOptions::field(),
        ];
    }
}
