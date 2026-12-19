# ADR 0113: Queue on-demand segment audience size recounts, locked by a status column

## Status

Accepted.

## Context

Admins wanted a segment's stored audience size refreshed without waiting for the hourly cron
(the edit page's Refresh button, a grid mass action). Counting a segment runs real aggregate
queries per condition and can take minutes on a big store, so counting inside the HTTP request
risks timeouts. A naive queue would still let repeated clicks, several admins, or the hourly cron
count the same segment several times at once and load the database for nothing.

## Decision

- The request only asks for a recount: `ordo.automation.segment.audience_size`, one message per
  segment id, consumed by a single sequential consumer (single-thread under
  `cron_consumers_runner`, `onlySpawnWhenMessageAvailable`).
- The lock is a status on the segment row itself (`audience_size_status`: idle/queued/running,
  plus `audience_size_requested_at`), flipped with one conditional UPDATE per transition
  (`Model\Segment\AudienceSizeRecountState`). Only the caller whose UPDATE changed the row
  publishes or counts. The hourly cron claims each segment the same way, so cron and consumer
  never count the same segment concurrently.
- A queued/running status older than 30 minutes counts as idle (crashed consumer).
- A segment counted in the last 5 minutes is not counted again on request or by the cron; the
  stored value is returned. Saving a segment clears its computed-at time, so a changed definition
  is never answered with the old count.
- The edit page polls a status endpoint (one primary-key read) with backoff 3 s / 5 s / 10 s,
  for at most 10 minutes; the grid only marks rows being recalculated, without polling.
- The result is stored with a column-only UPDATE instead of a full model save, so a concurrent
  admin edit of the segment is never overwritten by a stale loaded copy.

## Alternatives considered

- **Count synchronously in the request** (the first version of this feature): simplest, but a
  big store can time out, and nothing stops concurrent duplicate counts.
- **A cache or `LockManagerInterface` lock**: would need a second source of truth next to the
  row and does not survive a cache flush or show up in the grid; the row status is atomic,
  visible to the grid for free, and recovers from crashes through its own timestamp.
- **Deduplicating messages in the queue**: Magento's queue has no built-in deduplication, and
  the cron path would still need its own lock.

## Consequences

- Stores need the new consumer running (Magento's cron consumer runner starts it by default; a
  custom supervisor setup must add it).
- Two new columns on `ordo_segment`.
