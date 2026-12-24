<?php
declare(strict_types=1);

namespace Ordo\Automation\Plugin\Email;

use Magento\Framework\Mail\MimeInterface;
use Magento\Framework\Mail\MimePartInterfaceFactory;
use Ordo\Automation\Helper\Config;
use Ordo\Automation\Model\Email\PendingMessageIdHolder;
use Ordo\Automation\Model\Email\TrackedLinkBuilder;

/**
 * Adds open and click tracking to the HTML of the emails Ordo logs. TransportBuilder creates the
 * body through this factory just before the message itself, while the id of the message is still
 * queued (see EmailMessageMessageIdPlugin); for any other email there is no id and nothing changes.
 */
class MimePartTrackingPlugin
{
    public function __construct(
        private readonly PendingMessageIdHolder $pendingMessageIdHolder,
        private readonly Config $config,
        private readonly TrackedLinkBuilder $trackedLinkBuilder
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array{array<array-key, mixed>}
     */
    public function beforeCreate(MimePartInterfaceFactory $subject, array $data = []): array
    {
        $messageId = $this->pendingMessageIdHolder->getMessageId();
        $storeId = $this->pendingMessageIdHolder->getStoreId();
        $content = $data['content'] ?? null;
        if ($messageId !== null
            && is_string($content)
            && ($data['type'] ?? null) === MimeInterface::TYPE_HTML
            && $this->config->isOwnEmailTrackingEnabled($storeId)
        ) {
            $data['content'] = $this->trackedLinkBuilder->addTracking($content, $messageId, $storeId);
        }

        return [$data];
    }
}
