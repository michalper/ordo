# ADR 0118: The RFM report grid reads the nightly stored scores

## Status

Accepted.

## Context

The RFM report grid (Customers → RFM) computed everything live on every load: a GROUP BY over
all non-canceled orders, then three `NTILE(5)` window functions over every customer, and the
grid's COUNT query repeated it. On the large-store seed (50k customers, 500k orders) one load
took 9-10 s before the page even rendered. AGENTS.md "Performance rules" says admin grids must
not aggregate the whole order history on every load.

`Cron\RecomputeRfmScores` already stores, every night, each customer's RFM percentiles and 1-5
quintiles in `ordo_customer_rfm_score` - the values segment conditions and Customer 360's RFM
label use.

## Decision

- `ordo_customer_rfm_score` also stores the raw order count, spend (`base_grand_total` sum) and
  last order date the nightly run already computes.
- The grid lists `customer_entity` joined to that table by primary key and computes nothing over
  orders. "Days since last order" is still counted from now, from the stored last order date.
- The page says when the scores were calculated, or that they have not been calculated yet (a
  fresh install before the first nightly run). No live calculation in the request, same rule as
  ADR 0116.

## Consequences

- The grid is as fresh as the last nightly run; a customer registered since then shows empty
  score columns until the next run. Order count, spend and last order date are exactly what the
  live aggregate gave at that moment (integration test compares them for every customer).
- The R/F/M quintiles in the grid change meaning: they are now the percentile-based buckets the
  rest of the module uses, not equal-size `NTILE(5)` buckets. On the seed about a fifth to a
  quarter of customers get a different digit. The old buckets split customers with identical
  values (for example the many customers with no orders) into different quintiles in arbitrary
  order; the stored ones put equal values in the same quintile, and the grid now agrees with
  Customer 360 and with what the RFM segment conditions match.

## Alternatives considered

- **Store the `NTILE(5)` buckets as extra columns** to keep the old numbers: two different
  "quintiles" for the same customer in one module, and the grid would keep disagreeing with
  Customer 360. Rejected.
- **Cache the live query result**: still one 10 s load per cache lifetime, and the COUNT query
  on top.
