<?php
declare(strict_types=1);

namespace Ordo\Automation\Model;

use Magento\Framework\DataObject\IdentityInterface;
use Ordo\Automation\Model\ResourceModel\ContentBlock as ContentBlockResource;

/**
 * A reusable, admin-authored piece of email content — see etc/db_schema.xml's
 * ordo_content_block comment. Admin-only, a named, toggleable top-level entity like Segment.
 *
 * Its identity (ordo_content_block_{id}) tags every cached storefront page that renders it
 * (Block\Frontend\ContentBlock\Render); saving or deleting it through the resource model fires
 * Magento's clean_cache_by_tags with this model, which purges those pages from Varnish/the
 * built-in page cache.
 */
class ContentBlock extends AbstractNamedToggleableEntityModel implements IdentityInterface
{
    public const string CACHE_TAG = 'ordo_content_block';

    protected function _construct(): void
    {
        $this->_init(ContentBlockResource::class);
    }

    public function getIdentifier(): string
    {
        return (string) $this->getData('identifier');
    }

    public function setIdentifier(string $identifier): self
    {
        $this->setData('identifier', $identifier);
        return $this;
    }

    public function setName(string $name): self
    {
        $this->setData('name', $name);
        return $this;
    }

    public function getType(): string
    {
        return (string) $this->getData('type');
    }

    public function setType(string $type): self
    {
        $this->setData('type', $type);
        return $this;
    }

    public function getConfig(): ?string
    {
        $config = $this->getData('config');
        return $config === null ? null : (string) $config;
    }

    public function setConfig(?string $config): self
    {
        $this->setData('config', $config);
        return $this;
    }

    public function setEnabled(bool $enabled): self
    {
        $this->setData('enabled', $enabled);
        return $this;
    }

    /**
     * Decoded type-specific config, e.g. {"html": "..."} for a snippet or
     * {"feed_url": "...", "item_count": 5} for rss — never throws, an empty/invalid JSON
     * blob just resolves to an empty array.
     *
     * @return array<string, mixed>
     */
    public function getConfigArray(): array
    {
        $config = $this->getConfig();
        if ($config === null || $config === '') {
            return [];
        }

        $decoded = json_decode($config, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $config
     */
    public function setConfigArray(array $config): self
    {
        $this->setConfig((string) json_encode($config));
        return $this;
    }

    /**
     * @return string[]
     */
    public function getIdentities(): array
    {
        $id = $this->getEntityId();

        return $id !== null ? [self::CACHE_TAG . '_' . $id] : [];
    }
}
