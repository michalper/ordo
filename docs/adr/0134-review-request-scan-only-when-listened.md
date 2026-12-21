# ADR 0134: Review request scan runs only when a campaign listens, within a 4-minute budget

## Status

Accepted.

## Context

`ScanReviewRequestDue` claimed every completed order in its window (a log row, under a lock)
before dispatching `review_request_due`, whether or not any campaign used that trigger. Claiming
costs ~5 ms per order. The first run after switching the feature on finds a month of orders
(18,782 on the 50k-customer test store): ~90 s, and the run had no time limit.

## Decision

- If no enabled campaign listens for `review_request_due`, the cron returns without reading or
  claiming any order (the same cached check the exit-intent, empty-search and tag-added triggers
  use).
- Otherwise orders are claimed and dispatched with a 240 s budget checked before each order; the
  rest stay unclaimed for the next hourly run.

## Consequences

- No campaign: the run takes ~0.1 s and writes nothing.
- A campaign enabled later receives every order that is still inside the window
  (`max_age_days`, 30 by default) instead of only orders that become due after it was enabled.
  With `max_age_days = 0` (no limit) that is the whole order history - the same thing that
  setting already means when the feature is first switched on.
