<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Email;

use Magento\Framework\App\ResourceConnection;
use Ordo\Automation\Model\MessageLogEvent;
use Ordo\Automation\Model\MessageLogEventWriter;

/**
 * Saves the opens and clicks the store's own tracking sees (docs/adr/0162). Each email counts one
 * open, and one click per link, however often its address is loaded: the addresses are public, so
 * the event table must not grow with every request.
 */
class EmailEngagementRecorder
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly MessageLogEventWriter $messageLogEventWriter
    ) {
    }

    public function recordOpened(string $messageId): void
    {
        $messageLogId = $this->findMessageLogId($messageId, MessageLogEvent::TYPE_OPENED, null);
        if ($messageLogId !== null) {
            $this->messageLogEventWriter->recordOpened($messageLogId);
        }
    }

    public function recordClicked(string $messageId, string $url): void
    {
        $messageLogId = $this->findMessageLogId($messageId, MessageLogEvent::TYPE_CLICKED, $url);
        if ($messageLogId !== null) {
            $this->messageLogEventWriter->recordClicked($messageLogId, $url);
        }
    }

    /**
     * @return int|null null when there is nothing to save: the message is unknown, or this event is
     *     saved already
     */
    private function findMessageLogId(string $messageId, string $eventType, ?string $url): ?int
    {
        if ($messageId === '') {
            return null;
        }

        $connection = $this->resourceConnection->getConnection();
        $sameEvent = $connection->quoteInto('e.message_log_id = l.entity_id AND e.event_type = ?', $eventType);
        if ($url !== null) {
            $sameEvent .= $connection->quoteInto(' AND e.url = ?', $url);
        }
        $messageLogId = $connection->fetchOne(
            $connection->select()
                ->from(['l' => $this->resourceConnection->getTableName('ordo_message_log')], ['entity_id'])
                ->joinLeft(
                    ['e' => $this->resourceConnection->getTableName('ordo_message_log_event')],
                    $sameEvent,
                    []
                )
                ->where('l.provider_message_id = ?', '<' . $messageId . '>')
                ->where('e.entity_id IS NULL')
        );

        return is_numeric($messageLogId) ? (int) $messageLogId : null;
    }
}
