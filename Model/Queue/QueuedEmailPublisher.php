<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Queue;

use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Hands one ready email to QueuedEmailConsumer, for emails caused by a customer's own request
 * (registration): rendering the template and talking to the mail server would otherwise make the
 * customer wait, up to the mail server's timeout. See docs/adr/0139.
 */
class QueuedEmailPublisher
{
    public const string TOPIC = 'ordo.automation.email';

    public function __construct(
        private readonly PublisherInterface $publisher,
        private readonly SerializerInterface $serializer,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @param array<string, scalar|null> $templateVars
     * @param StoreInterface|null $store the store to send from, the current one by default - the
     *   consumer has no current store of its own
     */
    public function publish(
        string $templateIdentifier,
        array $templateVars,
        string $toAddress,
        string $toName = '',
        ?StoreInterface $store = null
    ): void {
        $this->publisher->publish(self::TOPIC, $this->serializer->serialize([
            'template' => $templateIdentifier,
            'vars' => $templateVars,
            'to' => $toAddress,
            'name' => $toName,
            'store_id' => (int) ($store ?? $this->storeManager->getStore())->getId(),
        ]));
    }
}
