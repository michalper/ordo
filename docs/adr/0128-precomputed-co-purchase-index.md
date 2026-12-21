# ADR 0128: Precomputed "bought together" index for product recommendations

## Status

Accepted.

## Context

`ProductRecommender` worked out "customers who bought X also bought Y" live, inside every call:
the order success page cross-sell, the recommendation content block and the
`add_product_recommendations` campaign action. It found up to 500 other buyers of any of the
customer's SKUs, then grouped everything those buyers ever bought. On the large-store seed (50k
customers, 500k orders, 1.5M order lines) that took a median 5.6 s and up to 23 s per call,
because both steps scan order lines in proportion to how popular the customer's products are.

## Decision

A new table `ordo_product_co_purchase` stores, per SKU, the 20 SKUs its recent buyers also
bought and how many of them did. `Cron\RefreshCoPurchaseIndex` rebuilds it one SKU at a time in
SKU order, 4 minutes per hourly run, keeping its place in a flag and removing rows of SKUs no
longer ordered once a full cycle ends. Every per-SKU rebuild is bounded: 100 buyers taken from
the SKU's latest 200 order lines, and each buyer's latest 30 order lines. A request sums the
stored counts over the customer's own SKUs and leaves those out (one indexed read).

Measured on the same seed: 2-80 ms per recommendation (warm), ~100 ms median per SKU to rebuild,
so a 20k-SKU store is fully rebuilt in about 11 runs.

## Alternatives considered

- **Cache the live result per customer.** Still runs the slow query on every first visit and
  after every expiry; doesn't bound the worst case.
- **Rebuild the whole table in one cron run.** 20k SKUs take ~35 minutes; a run that long would
  overlap the next one and break the module's per-run cap.
- **Incremental update from new orders only.** Counts depend on who else bought a SKU, so one new
  order changes the rows of every SKU its buyer ever bought; the bounded rolling rebuild is far
  simpler and keeps the same freshness for recommendations (hours).

## Consequences

- Recommendations reflect orders up to a few hours old instead of the current second. On a fresh
  install the index is empty until the cron runs, and recommendations fall back to best-sellers,
  as they did before for customers with no co-purchase signal.
- The score is now "sum over the customer's SKUs of buyers who also bought Y", not "distinct
  buyers of any of their SKUs who also bought Y". On the seed data the top four overlap
  heavily with the old results (3-4 of 4 for the customers measured), in a slightly different order.
- The table is bounded at 20 rows per ordered SKU.
