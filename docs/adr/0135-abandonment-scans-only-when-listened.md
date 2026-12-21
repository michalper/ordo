# ADR 0135: Browse and wishlist abandonment scans run only when a campaign listens, within a 4-minute budget

## Status

Accepted.

## Context

`SendBrowseAbandonmentReminders` and `SendWishlistAbandonmentReminders` (both on
`AbstractCappedTriggerDispatchCron`) claimed every due customer/product row whether or not any
campaign used the trigger. On the 50k-customer test store the browse scan finds 49,813 rows for
12,401 customers. With no campaign that is ~4 minutes of claims (~5 ms each) for dispatches nobody
receives. With a campaign it ran at ~1 customer per second: one run of ~3.5 hours, with no limit.

## Decision

- Same as ADR 0134: no enabled campaign for the trigger, no scan and no claims.
- Otherwise a 240 s budget, checked before each row. After it, no new customer is dispatched, but
  the remaining items of customers already dispatched in this run are still logged as handled.
  Breaking out of the loop instead would leave those items unclaimed, and the next run would send
  the same customer a second trigger for another product - against the one-trigger-per-customer
  rule in the base class (see ADR 0065 for the base class itself).

## Consequences

- No campaign: the browse run takes ~0.1 s and writes nothing.
- With a campaign, a large backlog is worked through over several runs (291 and 444 customers in
  two 4-minute runs on the test store) instead of one multi-hour run.
- After the deadline the run still walks the remaining rows to cover already-dispatched customers;
  that costs one claim per such item, bounded by the items of customers this run dispatched.
- A campaign enabled later receives rows still inside the `max_age_days` window, as in ADR 0134.
