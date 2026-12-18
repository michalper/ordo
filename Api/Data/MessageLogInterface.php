<?php
declare(strict_types=1);

namespace Ordo\Automation\Api\Data;

/**
 * One outbound message (email, SMS, WhatsApp, push...) as the REST API shows it - read-only.
 * See docs/adr/0108.
 */
interface MessageLogInterface
{
    /**
     * @return int|null
     */
    public function getEntityId(): ?int;

    /**
     * @return string
     */
    public function getChannel(): string;

    /**
     * @return int|null
     */
    public function getCustomerId(): ?int;

    /**
     * @return string
     */
    public function getToAddress(): string;

    /**
     * @return string|null
     */
    public function getProviderMessageId(): ?string;

    /**
     * @return string
     */
    public function getStatus(): string;

    /**
     * @return string|null
     */
    public function getErrorCode(): ?string;

    /**
     * @return int|null
     */
    public function getCampaignId(): ?int;

    /**
     * @return string|null
     */
    public function getVariant(): ?string;

    /**
     * @return string|null
     */
    public function getSentAt(): ?string;

    /**
     * @return string|null
     */
    public function getUpdatedAt(): ?string;
}
