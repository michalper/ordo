# ADR 0117: Stored segment membership, written by the audience size recount

## Status

Accepted. Supersedes the "membership is computed live" parts of ADR 0108 (REST) and ADR 0075
(segment blast).

## Context

Every reader of "who is in this segment" resolved it live with `SegmentMemberResolver` /
`SegmentMatcher`, inside the request or on every cron tick. On the large-store seed
(`Test/Perf/perf-seed.sh`, 50k customers, segments of up to 19k members):

- the RFM grid's "Matching segments" column resolved every enabled segment on a cold cache
  (18-19 s per grid load, 13 s warm);
- the Overlap page resolved both segments per Compare (7 s);
- `GET /V1/ordo/segments/:id/customers` resolved the segment and returned every member in one
  response (5.7 s, 122 KB, no paging);
- the Bulk action request resolved the segment and published one message per 500 members
  (6.1 s, 39 messages for one click);
- the segment blast cron re-resolved every blast segment every 5 minutes, forever (3.6-5 s and
  35 queries per tick even when nothing changed).

AGENTS.md "Performance rules" says no work that grows with store data inside a request, and no
cron that repeats a full recomputation when nothing changed.

The audience size recount (hourly cron plus the on-demand recount queue) already resolves every segment's members - hourly
for all segments, on demand for one - and then throws the ids away after counting them.

## Decision

- **New table `ordo_segment_member`** (segment_id, customer_id; primary key on both, index on
  customer_id, foreign keys to `ordo_segment` and `customer_entity` with ON DELETE CASCADE) plus
  `ordo_segment.members_computed_at`.
- **The recount writes it in the same pass** (`SegmentAudienceSizeRecalculator::recountClaimed()`
  -> `SegmentMemberStore::replace()`): the resolved ids are diffed against the stored rows and only
  the difference is inserted/deleted, in chunks of 1000. Inserts select from `customer_entity`, so
  a customer deleted between the resolve and the write is skipped rather than failing the foreign
  key and the whole recount. No new cron, no new lock: the existing recount claim already
  serialises it.
- **`members_computed_at` NULL means "never stored"** - a new segment, a segment saved since its
  last recount (the save clears it, as it already cleared `audience_size_computed_at`), or an
  upgraded install before its first recount. The recount cooldown does not apply to such a
  segment, so the first request for it is always queued.
- **Readers use the stored rows:**
  - RFM "Matching segments" column: one query for the customer ids on the current grid page, only
    segments that are enabled and have stored members. The per-request resolve and its cache are
    gone.
  - Overlap: COUNT and a self-join over stored rows. A segment without stored members returns
    "not calculated yet" and queues its recount.
  - REST `/segments/:id/customers`: paged (`pageSize`, default 1000, capped at 5000;
    `currentPage`, default 1), ordered by customer id. Never computed -> HTTP 400 with "not
    calculated yet", recount queued. This is a breaking change for an integration that expected
    every member in one response; it now has to page. Acceptable for a read-only endpoint released
    weeks ago with a tiny install base, and returning 19k ids unpaged was the bug.
  - Bulk action: the request publishes one small message (segment, action, params, a fresh batch
    id) and returns. The consumer resolves the segment live - a bulk action acts on the members as
    of the click, not as of the last recount - and republishes the members in chunks of 500 on the
    same topic. All chunks share the batch id, so the per-customer claims from #658 still make a
    redelivered chunk (or a redelivered fan-out message) skip customers already handled.
  - Segment blast cron: first run for a segment refreshes membership inline (resolve + store, the
    same recount), later ticks read stored members and refresh only when they are older than an
    hour (`MEMBERSHIP_MAX_AGE_SECONDS`). If another process holds the segment's recount claim, the
    tick skips that segment and tries again next tick.
- **No prune cron**: rows go away with their segment or customer through the foreign keys, and a
  recount deletes members who left.

## Staleness

Stored membership is as fresh as the segment's last recount: at most an hour (the hourly recount
cron), or immediately after "Refresh" next to the audience size on the segment page. The Overlap
page says so. Customers who join a segment reach a segment blast up to an hour later than before
(maintainer decision: hourly is fine). Bulk actions are not affected (resolved live by the
consumer).

## Consequences

- Readers are constant-time in the number of segments resolved: RFM 13 s (the rest is the RFM
  grid's own order aggregation, a separate task), Overlap 2.2 s, REST 2 s per page, Bulk POST
  2.1 s with one message, blast steady tick 0.15 s and 26 queries. The hourly recount gets slower
  only on the first pass that fills the table (9.8 s vs 8.3 s for all seed segments), then 5.6 s.
- The table holds one row per (segment, member). On the seed that is ~42k rows; it grows with
  segment sizes, not with time.
- The RFM column shows nothing for a segment until its first recount, and shows membership as of
  that recount rather than live.
- The blast cron still loads a segment's member ids into PHP to diff against its claims; a
  SQL anti-join against the claim table would avoid that and is left as a separate task.
