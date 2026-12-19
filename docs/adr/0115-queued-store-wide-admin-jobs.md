# ADR 0115: Queue store-wide admin "run now" jobs through one generic job queue

## Status

Accepted.

## Context

Some admin buttons run a whole store-wide job inside the request: "Recalculate Now" on the
Reorder Cycles grid ran the full nightly recalculation (15-19 s and 250 MB on the large-store
seed), and the shopping feed "Refresh Now" regenerates every feed. AGENTS.md "Performance rules"
says such work goes to the queue, deduplicated, with a cheap status endpoint. ADR 0113 did this
for segment recounts with a status column on each segment row; these jobs have no row of their
own to carry that status.

## Decision

- One topic, `ordo.automation.background_job`, whose message is a job code, and one single,
  sequential consumer (`Model\Queue\BackgroundJobConsumer`) that runs the job registered for
  that code in di.xml (`Model\BackgroundJob\BackgroundJobInterface`). A new heavy admin job is a
  class plus a di.xml item, not a new topic, consumer and supervisor entry.
- The lock and status live in `ordo_background_job`, one row per job code, flipped with the same
  conditional UPDATEs as ADR 0113 (`Model\BackgroundJob\BackgroundJobState`): idle -> queued ->
  running -> idle. Only the request that queues the job publishes; a queued/running status older
  than an hour counts as idle (crashed consumer); a job that finished within 5 minutes is not
  queued again.
- The row also keeps when the last queued run finished and its one-line result. The admin page
  renders it (one primary-key read) and polls a per-feature status endpoint with the 3 s / 5 s /
  10 s backoff of ADR 0113, stopping after 10 minutes.
- The nightly cron keeps calling the job directly; it does not take the lock. The status line
  says "last run from this page", not the last nightly run.

## Alternatives considered

- **A topic and consumer per job** (the ADR 0113 shape): every new job would need its own
  communication/queue XML, consumer process and sandbox supervisor entry, for jobs that are rare
  and should not run in parallel anyway.
- **Store the status in the `flag` table**: flag data is a serialized blob, so the "only one
  caller wins" transition cannot be a single conditional UPDATE.
- **Make the nightly cron take the lock too**: would also show the nightly run on the page and
  stop an admin run overlapping a nightly one, but changes every cron entry point for an overlap
  that needs an admin clicking at the cron's exact minute; can be added per job later.

## Consequences

- Stores need the new consumer running (Magento's cron consumer runner starts it by default; a
  custom supervisor setup must add `ordo.automation.background_job`).
- A queued job runs after the job before it finishes; a long job delays the next admin request.
- Jobs using it: reorder cycle recalculation, product feed "Refresh Now" (`product_feed_refresh`;
  per-store results stay in the product feed run log, the job keeps only a one-line summary).
