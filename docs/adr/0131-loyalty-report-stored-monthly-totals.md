# ADR 0131: Loyalty points report reads stored monthly totals

## Status

Accepted.

## Context

The loyalty points report grid grouped the whole `ordo_loyalty_points_ledger` by month on every
load, once for the row count and once for the page. The ledger is append-only and grows with every
order that earns points. With ~495k ledger rows on the large-store seed a load took ~1.6 s, in an
admin HTTP request.

## Decision

`ordo_loyalty_points_monthly` holds one row per month (earned, redeemed, expired, net).
`Cron\RefreshLoyaltyPointsMonthly` rebuilds it hourly from the ledger in one transaction: delete
all rows, then INSERT ... SELECT with the same GROUP BY the grid used. A data patch fills it on
upgrade. The grid keeps its running-total and redemption-rate columns, computed over the stored
months instead of the live aggregate.

Measured on the same seed: grid ~1 ms with identical rows; the rebuild ~0.6 s.

## Alternatives considered

- **Recount only recent months.** Cheaper as the ledger grows, but a customer erasure deletes
  ledger rows from any month, and the totals would keep them.
- **Update the totals on every ledger write.** Exact and instant, but adds a write to checkout and
  every place that writes the ledger, and still misses erasures.

## Consequences

- Totals can be up to about an hour old.
- The rebuild still reads the whole ledger, now in a cron instead of a request: ~0.6 s per ~500k
  rows. If that ever matters, switch to recounting recent months plus a rebuild after erasure.
