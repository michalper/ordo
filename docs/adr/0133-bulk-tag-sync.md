# ADR 0133: Tagging crons write tags in bulk and announce them only to listening campaigns

## Status

Accepted.

## Context

`CustomerTagManager::syncTagForSet()` (used by the inactive, churn-risk and reorder-at-risk tagging
crons) inserted one row per customer and fired `ordo_customer_tag_added` for each, which always
queued a `tag_added` campaign dispatch message. On the large-store seed (50k customers) the first
inactive-tagging run added 41,808 tags in ~8 minutes and queued 41,808 messages, even with no
campaign using the `tag_added` trigger.

## Decision

- Tags are added with one multi-row INSERT per 1,000 customers and removed with one DELETE per
  1,000. If the INSERT hits the unique (customer, tag) key because an overlapping run tagged
  someone after the pre-check, the whole chunk is rolled back by MySQL and retried one customer at
  a time through `addTagIfAbsent()`, so nobody is counted or announced twice.
- `DispatchTagAddedCampaigns` now extends `AbstractDispatchListenedCampaignsOnEvent`, like the
  exit-intent and empty-search triggers: it queues a message only when an enabled campaign listens
  for `tag_added`.

## Consequences

- No `tag_added` campaign: 41,808 tags in ~2.5 s, no queue messages (was ~8 min, 41,808 messages).
- With a `tag_added` campaign the run still takes ~8 minutes: publishing one queue message per
  customer is the remaining cost. Each customer still needs its own condition check, so batching
  messages would only save queue overhead at the price of a new consumer; left for later.
- A campaign enabled after a tag was added does not react to that tag. Before, it could if it was
  enabled before the queued message was processed; that short window is gone, as it already is for
  the exit-intent and empty-search triggers.
