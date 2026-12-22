<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Queue;

use Magento\Framework\Serialize\SerializerInterface;
use Ordo\Automation\Model\Campaign\Action\SendRetrier;
use Ordo\Automation\Model\Cron\ReminderEmailSender;
use Psr\Log\LoggerInterface;

/**
 * Sends what QueuedEmailPublisher queued. A send that fails on every attempt is logged and
 * dropped, as it was when these emails were sent inside the request (with one attempt).
 */
class QueuedEmailConsumer
{
    public function __construct(
        private readonly SerializerInterface $serializer,
        private readonly ReminderEmailSender $reminderEmailSender,
        private readonly SendRetrier $sendRetrier,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(string $message): void
    {
        try {
            /**
             * @var array{
             *     template: string,
             *     vars: array<string, mixed>,
             *     to: string,
             *     name: string,
             *     store_id: int
             * } $email
             */
            $email = $this->serializer->unserialize($message);
            $this->sendRetrier->attempt(fn () => $this->reminderEmailSender->send(
                $email['template'],
                $email['vars'],
                $email['to'],
                $email['name'],
                $this->reminderEmailSender->getStore($email['store_id'])
            ), channel: 'email');
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('Ordo_Automation: failed to send a queued email: %s', $e->getMessage()));
        }
    }
}
