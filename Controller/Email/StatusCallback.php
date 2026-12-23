<?php
declare(strict_types=1);

namespace Ordo\Automation\Controller\Email;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\ConsentChannel;
use Ordo\Automation\Model\ConsentManager;
use Ordo\Automation\Model\CustomerEmailLookup;
use Ordo\Automation\Model\Email\SendGridSignatureValidator;
use Ordo\Automation\Model\MessageLog;
use Ordo\Automation\Model\MessageLog\StatusDowngradeGuard;
use Ordo\Automation\Model\MessageLogEvent;
use Ordo\Automation\Model\MessageLogEventWriter;
use Ordo\Automation\Model\ResourceModel\MessageLog as MessageLogResource;
use Ordo\Automation\Model\ResourceModel\MessageLog\CollectionFactory as MessageLogCollectionFactory;
use Ordo\Automation\Plugin\Email\EmailMessageMessageIdPlugin;
use Psr\Log\LoggerInterface;

/**
 * Public, unauthenticated endpoint registered once, by URL, in the SendGrid account's own Event
 * Webhook settings (not per-message like Twilio's statusCallback param — SendGrid pushes every
 * event for the whole account here) — same trust model as Controller\Sms\StatusCallback:
 * X-Twilio-Email-Event-Webhook-Signature (SendGrid's Event Webhook product is, confusingly,
 * "Twilio SendGrid" branded, hence the header name) is the mandatory trust boundary, checked
 * before anything else.
 *
 * Handles "delivered"/"bounce"/"dropped" (terminal delivery outcomes) and, as of a real-bug fix,
 * "unsubscribe"/"group_unsubscribe"/"spamreport" too — those three are opt-out signals a
 * recipient sent through their own mailbox/inbox provider rather than through this module's own
 * UI, and previously went straight into the "unhandled, silently skipped" bucket below: a
 * one-click unsubscribe or spam complaint never reached ConsentManager, so send_email kept
 * mailing someone who had, in every real sense, opted out (deliverability/compliance risk).
 *
 * "open"/"click" are handled too, as of the campaign funnel-analytics feature — but as new rows
 * in ordo_message_log_event (via MessageLogEventWriter), NOT by overwriting this row's own
 * `status`: a message can be opened/clicked more than once, and overwriting `status` would
 * destroy the earlier `delivered` signal the funnel still needs as a prior stage. SendGrid's
 * remaining event types (processed, deferred, resubscribe) still aren't terminal delivery
 * outcomes, opt-out signals, or funnel events, so they're still silently skipped, not an error.
 */
class StatusCallback extends Action implements HttpPostActionInterface, CsrfAwareActionInterface
{
    private const string SIGNATURE_HEADER = 'X-Twilio-Email-Event-Webhook-Signature';
    private const string TIMESTAMP_HEADER = 'X-Twilio-Email-Event-Webhook-Timestamp';

    /**
     * @var array<string, string> SendGrid event type => MessageLog::STATUS_* constant.
     */
    private const array EVENT_TO_STATUS = [
        'delivered' => MessageLog::STATUS_DELIVERED,
        'bounce' => MessageLog::STATUS_UNDELIVERED,
        'dropped' => MessageLog::STATUS_FAILED,
        'unsubscribe' => MessageLog::STATUS_OPTED_OUT,
        'group_unsubscribe' => MessageLog::STATUS_OPTED_OUT,
        'spamreport' => MessageLog::STATUS_OPTED_OUT,
    ];

    /**
     * @var array<string, string> SendGrid event type => MessageLogEvent::TYPE_* constant. A
     * separate map from EVENT_TO_STATUS above (not merged into it) since these events write a
     * new ordo_message_log_event row instead of updating ordo_message_log.status.
     */
    private const array EVENT_TO_LOG_EVENT_TYPE = [
        'open' => MessageLogEvent::TYPE_OPENED,
        'click' => MessageLogEvent::TYPE_CLICKED,
    ];

    public function __construct(
        Context $context,
        private readonly JsonFactory $resultJsonFactory,
        private readonly Config $config,
        private readonly SendGridSignatureValidator $signatureValidator,
        private readonly MessageLogCollectionFactory $messageLogCollectionFactory,
        private readonly MessageLogResource $messageLogResource,
        private readonly MessageLogEventWriter $messageLogEventWriter,
        private readonly ConsentManager $consentManager,
        private readonly CustomerEmailLookup $customerEmailLookup,
        private readonly StatusDowngradeGuard $statusDowngradeGuard,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $result = $this->resultJsonFactory->create();

        $signature = (string) $this->getRequest()->getHeader(self::SIGNATURE_HEADER);
        $timestamp = (string) $this->getRequest()->getHeader(self::TIMESTAMP_HEADER);
        $rawBody = (string) $this->getRequest()->getContent();

        $isValid = $signature !== '' && $timestamp !== '' && $this->signatureValidator->isValid(
            $this->config->getSendGridWebhookVerificationKey(),
            $timestamp,
            $rawBody,
            $signature
        );
        if (!$isValid) {
            $this->logger->error(
                'Ordo_Automation: rejected a SendGrid event webhook call with an invalid signature.'
            );

            return $result->setHttpResponseCode(403)->setData(['ok' => false]);
        }

        $events = json_decode($rawBody, true);
        if (!is_array($events)) {
            return $result->setData(['ok' => false, 'reason' => 'invalid_payload']);
        }

        $events = array_values(array_filter($events, 'is_array'));
        $logsByMessageId = $this->loadLogsByMessageId($events);

        foreach ($events as $event) {
            $this->processEvent($event, $logsByMessageId);
        }

        return $result->setData(['ok' => true]);
    }

    /**
     * One batched IN(...) load for every event's own message id in this webhook call, instead of
     * one query per event - found via a full-repo /simplify sweep, same "one query, not N"
     * reasoning as every other batch load in this module.
     *
     * @param array<int, array<array-key, mixed>> $events
     * @return array<string, MessageLog>
     */
    private function loadLogsByMessageId(array $events): array
    {
        $messageIds = [];
        foreach ($events as $event) {
            $eventType = (string) ($event['event'] ?? '');
            $messageId = $this->messageId($event);
            $isHandled = isset(self::EVENT_TO_STATUS[$eventType]) || isset(self::EVENT_TO_LOG_EVENT_TYPE[$eventType]);
            if ($isHandled && $messageId !== '') {
                $messageIds[$messageId] = true;
            }
        }

        if ($messageIds === []) {
            return [];
        }

        $collection = $this->messageLogCollectionFactory->create();
        $collection->addFieldToFilter('provider_message_id', ['in' => array_keys($messageIds)]);

        $logsByMessageId = [];
        foreach ($collection as $log) {
            /** @var MessageLog $log */
            $logsByMessageId[(string) $log->getProviderMessageId()] = $log;
        }

        return $logsByMessageId;
    }

    /**
     * Opens, clicks, unsubscribes and spam reports have no smtp-id, only the id sent along by
     * Plugin\Email\EmailMessageMessageIdPlugin. Messages sent before that have smtp-id at most.
     *
     * @param array<array-key, mixed> $event
     */
    private function messageId(array $event): string
    {
        $messageId = $event[EmailMessageMessageIdPlugin::SENDGRID_ARGUMENT] ?? $event['smtp-id'] ?? '';

        return is_string($messageId) ? $messageId : '';
    }

    /**
     * @param array<array-key, mixed> $event
     * @param array<string, MessageLog> $logsByMessageId
     */
    private function processEvent(array $event, array $logsByMessageId): void
    {
        $eventType = (string) ($event['event'] ?? '');
        $status = self::EVENT_TO_STATUS[$eventType] ?? null;
        $logEventType = self::EVENT_TO_LOG_EVENT_TYPE[$eventType] ?? null;
        $messageId = $this->messageId($event);

        // Unknown event type or no message id to look up by - nothing this webhook handles.
        if (($status === null && $logEventType === null) || $messageId === '') {
            return;
        }

        $log = $logsByMessageId[$messageId] ?? null;

        if ($log === null) {
            // SendGrid also retries on a non-2xx response for the whole batch - an unrecognized
            // smtp-id just means this one event is skipped, same reasoning as
            // Controller\Sms\StatusCallback's own unknown-MessageSid branch.
            $this->logger->info(sprintf(
                'Ordo_Automation: SendGrid event webhook for unknown smtp-id "%s" (event=%s).',
                $messageId,
                $eventType
            ));

            return;
        }

        if ($status !== null) {
            $this->applyStatus($log, $status, $event, $eventType);
        }

        if ($logEventType === MessageLogEvent::TYPE_OPENED) {
            $this->messageLogEventWriter->recordOpened((int) $log->getId());
        } elseif ($logEventType === MessageLogEvent::TYPE_CLICKED) {
            $url = isset($event['url']) ? (string) $event['url'] : null;
            $this->messageLogEventWriter->recordClicked((int) $log->getId(), $url);
        }
    }

    /**
     * @param array<array-key, mixed> $event
     */
    private function applyStatus(MessageLog $log, string $status, array $event, string $eventType): void
    {
        if ($this->statusDowngradeGuard->isDowngrade($log->getStatus(), $status)) {
            $this->logger->info(sprintf(
                'Ordo_Automation: ignored a SendGrid event webhook status downgrade for message '
                . 'log #%d (event=%s, current status=%s, incoming status=%s) - likely an '
                . 'out-of-order redelivery.',
                (int) $log->getId(),
                $eventType,
                $log->getStatus(),
                $status
            ));

            return;
        }

        $log->setStatus($status);
        $reason = $event['reason'] ?? $event['type'] ?? null;
        $log->setErrorCode($reason !== null ? (string) $reason : null);
        $this->messageLogResource->save($log);

        // Record the opt-out against the customer's actual consent state, not just this one
        // message's log row - otherwise the next send_email campaign action would mail them
        // again regardless, since SendEmail checks ConsentManager, not ordo_message_log.
        if ($status === MessageLog::STATUS_OPTED_OUT && $log->getCustomerId() !== null) {
            $this->consentManager->setConsent(
                $log->getCustomerId(),
                ConsentChannel::Email,
                false,
                'sendgrid_' . $eventType
            );
        }

        $this->stopEmailsToMissingAddress($log, $event, $eventType);
    }

    /**
     * Only a "bounce" of type "bounce" means that the address does not exist. Type "blocked" is a
     * refusal that can pass, for example a full mailbox or a rejected sender. The event may also be
     * about an address the customer has changed since.
     *
     * @param array<array-key, mixed> $event
     */
    private function stopEmailsToMissingAddress(MessageLog $log, array $event, string $eventType): void
    {
        $customerId = $log->getCustomerId();
        if ($customerId === null || $eventType !== 'bounce' || ($event['type'] ?? null) !== 'bounce') {
            return;
        }

        $email = $this->customerEmailLookup->getEmails([$customerId])[$customerId] ?? '';
        if (strcasecmp($email, $log->getToAddress()) === 0) {
            $this->consentManager->stopBouncedEmail($customerId);
        }
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
