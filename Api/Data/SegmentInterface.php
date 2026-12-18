<?php
declare(strict_types=1);

namespace Ordo\Automation\Api\Data;

/**
 * A customer segment as the REST API shows it - read-only: segments are built in the admin, where
 * their conditions are edited too. See docs/adr/0108.
 */
interface SegmentInterface
{
    /**
     * @return int|null
     */
    public function getEntityId(): ?int;

    /**
     * @return string
     */
    public function getName(): string;

    /**
     * @return bool
     */
    public function isEnabled(): bool;

    /**
     * @return string|null
     */
    public function getCreatedAt(): ?string;

    /**
     * @return string|null
     */
    public function getUpdatedAt(): ?string;
}
