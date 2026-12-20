<?php
declare(strict_types=1);

namespace Ordo\Automation\Model\Queue;

use Magento\Framework\App\CacheInterface;

/**
 * "An aggregation check for this customer/visitor is already queued" - lets
 * VisitorAggregationPublisher skip publishing a second message while the first one is still
 * waiting, so a burst of tracked events (a shopper clicking through ten products) costs one
 * queue message and one aggregation query instead of ten.
 *
 * VisitorAggregationConsumer clears the flag BEFORE it reads the visitor's events, so any event
 * written before that read is counted by it, and any event written after it publishes a fresh
 * message - a threshold crossed mid-burst is never missed, only checked once. The TTL is only a
 * safety net for a message that never gets consumed (consumer down, message dropped): after it,
 * events publish again.
 */
class VisitorAggregationPendingFlag
{
    public const int TTL_SECONDS = 600;
    private const string KEY_PREFIX = 'ordo_visitor_agg_pending_';

    public function __construct(private readonly CacheInterface $cache)
    {
    }

    /**
     * Marks the target as pending and returns true, or returns false if it already was.
     */
    public function claim(string $target): bool
    {
        $key = $this->key($target);
        if ((string) $this->cache->load($key) !== '') {
            return false;
        }

        $this->cache->save('1', $key, [], self::TTL_SECONDS);

        return true;
    }

    public function release(string $target): void
    {
        $this->cache->remove($this->key($target));
    }

    private function key(string $target): string
    {
        return self::KEY_PREFIX . hash('sha256', $target);
    }
}
