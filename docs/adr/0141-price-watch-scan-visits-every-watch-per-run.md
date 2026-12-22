# ADR 0141: The price watch scans visit every watch on each run

## Status

Accepted.

## Context

`ScanPriceDropAlerts` and `ScanBackInStockAlerts` checked one batch (200 watches by default) every
15 minutes. That kept a run short, but on a store with 20,000 watches each one was checked about
once in 25 hours: a one-day sale, or a product back in stock for a few hours, could pass unnoticed.

## Decision

- A run goes on batch by batch until every watch has been checked once, or 240 seconds have passed.
  The rotation on `last_scanned_at` is unchanged, so watches a run doesn't reach go first next time.
- Watches with nothing to record are stamped with one UPDATE per batch.
- Within the same `last_scanned_at` the scan reads product by product, so a product with many
  watchers is loaded in one or two batches. `product_id` was added to the scan index for this.
- `scan_batch_size` keeps its value but now only sets the size of one batch.

Rejected: a larger default batch size. It has to be guessed per store, and a store that never opens
the setting would still miss short sales.

## Consequences

- Measured on the test store, 20,000 watches on 2,000 products: a full pass took 3 to 8 s
  in repeated runs, instead of 100 runs 15 minutes apart. Without the product order the same pass took 50 s.
- A price drop on a product with very many watchers is still dispatched inside the cron; it stops
  after 240 seconds and continues on the next run.
