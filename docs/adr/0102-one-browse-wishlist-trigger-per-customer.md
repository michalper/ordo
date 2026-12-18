# ADR 0102: One browse/wishlist abandonment trigger per customer per run

## Status

Accepted.

## Context

`browse_abandoned` and `wishlist_abandoned` are dispatched per (customer, product) pair. A
customer who viewed or wishlisted twelve products and bought nothing got twelve triggers in
one cron run. With a `send_email` action on the campaign, that is twelve emails at once. The
frequency cap is off by default, so nothing else held this back.

Two ways to limit it:

- **One per run, the rest later.** Dispatch one item per customer per run and leave the others
  for later runs. The customer still gets all twelve messages, only spread out over time.
- **One per run, the rest marked handled.** Dispatch the newest item and log the customer's
  other due items from the same run as handled, so they never come back.

## Decision

One per run, the rest marked handled (decided with the maintainer). Each scan returns rows
newest first. `AbstractCappedTriggerDispatchCron` dispatches the first row per customer and
claims the rest without dispatching. A claim still goes through the same crash-safe
claim-before-dispatch path, and a failed dispatch doesn't count as the customer's one trigger.

## Consequences

- One browsing session (or one wishlist) leads to one message, about the newest item.
- The items that were skipped count as one reminder each. A store with `max_reminders` above 1
  gets one follow-up per customer per round, not one per item.
- The trigger still carries a single `product_sku`, so a campaign can't list all the items the
  customer looked at. If that's needed later, it means a new context field, not a change to
  this rule.
