# ADR 0114: Precompute the best-seller ranking in an hourly cron

## Status

Accepted.

## Context

Product recommendations (the order success page cross-sell, the on-site recommendation content
block, the `add_product_recommendations` campaign action) pad co-purchase results with the store's
overall best-sellers. That ranking was a `GROUP BY sku` / `SUM(qty_ordered)` over every
non-canceled order line, run inside the request. Its "60 second cache" was a property on the PHP
object, so in practice it lived for one request: every guest on the success page paid the full
scan. On the large-store seed (500k orders, ~1.5M order lines) that is about 11 seconds per request.

## Decision

- `Cron\RefreshBestSellerRanking` (hourly, minute 40) computes the top 200 with the same query and
  tie-break as before and stores the list in Magento's `flag` table
  (`Model\Recommendation\BestSellerRanking`, flag `ordo_automation_best_seller_ranking`).
- Requests and campaign actions only read that list. Until the cron has run once the list is
  empty, so recommendations have no best-seller padding for at most an hour after installing.

## Alternatives considered

- **Magento cache with a TTL, computed on a miss**: the first request after every expiry or cache
  flush still runs the 11-second scan, and several concurrent misses run it in parallel.
- **Compute on a miss only when nothing is stored yet**: same stampede right after an upgrade on a
  big store, which is exactly when traffic is not expecting it.
- **A dedicated table**: one row of 200 SKUs does not need its own schema; the flag table already
  holds similar module state (`CalculateProductPerformance`'s watermark) and survives cache flushes.

## Consequences

- The fallback ranking can be up to an hour old. A product that starts selling now joins the
  best-sellers at the next run instead of immediately.
- MFTF tests that expect a just-placed order to show up as a best-seller run the cron job first.

## Update: ranked from stored totals

The hourly job still summed every order line (11 s on the large-store seed, growing with the order
history). `ordo_product_performance.purchase_count` already holds the same number per SKU, kept
current from new and canceled orders. The job now brings those totals up to date and ranks them,
which takes about 0.1 s. The top 200 was the same set of products on the seed.

Ties are now broken by the SKU's newest order line instead of the newest non-canceled order date.
A product whose newest order line belongs to a canceled order can therefore rank above another with
exactly the same number of units sold.
