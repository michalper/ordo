# ADR 0126: Reminder history prune keeps each log as long as its feature reads it

## Status

Accepted.

## Context

Nine per-feature "already reminded" logs (reorder, offer expiry, cart, checkout, browse and wishlist
abandonment, credit limit alerts, loyalty points expiring, stalled payment) grew forever. They
are not only history: each cron reads its log to avoid a second send. Deleting a row the cron
can still match would send the same reminder again, so a plain "older than N days" prune is
not safe for every table.

## Decision

- One installation-wide setting, "Delete reminder history after N days" (System Health,
  default 90), and one nightly cron, `Cron\PruneReminderLogs`, that walks all nine tables with
  the batched deleter (ADR 0124) and one shared time budget.
- Per table, the cutoff is the setting or the longest window in which that feature can still
  match the row plus one day, whichever is older. The window is read from the feature's own
  settings, taking the longest across the default scope and every store view:
  - reorder and offer expiry: none (the send day is one fixed date);
  - cart and checkout abandonment: Magento's quote lifetime (older carts are deleted by Magento);
  - browse abandonment: tracking retention (older views are deleted);
  - wishlist abandonment: delay + max age, and the table is skipped while any store has max age
    0 (no limit);
  - credit limit alerts: the cooldown;
  - loyalty points expiring: the warning window.
- Stalled payment has no age limit at all (one reminder per order ever), so its rows are deleted
  only once the order is no longer awaiting payment.
- No new index on the timestamp columns. Each batch reads the primary key and filters by date;
  rows are inserted in time order, so the old ones are found first, and a run with nothing left
  to delete scans only the last 90 days of a small table (4 ms for 22,000 rows on the large-store
  seed). An index would cost every reminder insert for a query that runs once a night.

Rejected alternatives:

- A separate setting per feature: eight extra settings for the same decision, and each would
  still need the same floor to stay safe.
- Adding a lower age bound to the stalled payment cron instead of the order-state guard: changes
  who gets reminded, which is outside a cleanup change.

## Consequences

- The reorder cycle grid's "reminders sent" and "reordered" columns now count the retained
  history only (90 days by default), not the whole life of the cycle.
- Raising a feature window (for example the wishlist max age) keeps that table's rows longer
  automatically; no one needs to remember to raise the retention as well.
