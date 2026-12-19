# ADR 0119: The cohort retention report reads a nightly rebuilt table

## Status

Accepted.

## Context

The Cohort Retention report grid built the whole cohort table from `sales_order` on every load:
first order per customer, every distinct (customer, order month), then grouping by cohort and
month - and the grid's COUNT query repeated it. On the large-store seed (50k customers, 500k
orders) one load took about 12 s (6 s page + 6 s count). AGENTS.md "Performance rules" says admin
grids must not aggregate the whole order history on every load.

The output is tiny (a few hundred rows: cohort months times months since first purchase), so
there is nothing to narrow per page - every row is an aggregate over all orders.

## Decision

- `Cron\RecomputeCohortRetention` rebuilds `ordo_cohort_retention` every night at 01:30
  (`Model\CohortRetention\CohortRetentionTableBuilder`). It reads customers a page at a time by
  `customer_id` and adds up per-customer counts in PHP, then replaces the table in one
  transaction. `retention_rate` is computed by the database with the expression the grid used,
  so the rounding is identical.
- The rows are stored once for every customer (`acquisition_campaign_id` 0) and once per
  acquisition campaign for only that campaign's customers, so the grid's acquisition-campaign
  filter (ADR 0029) keeps recomputing cohort size and rate against the narrowed customer set.
- The grid is a plain listing of that table.
- Not chosen: an incremental update on new orders. A late cancellation can move a customer's first
  order and so their cohort, which turns an incremental update into a recount of that customer's
  whole history; a full nightly rebuild takes 3-6 s on the seed and has no such cases.
- No pruning: the table is a small aggregate, not a log.

## Consequences

- The report is as fresh as the last nightly run, and empty on a new install or upgrade until the
  first run (the page says so).
- On the seed, every stored row equals the old live result (1,282 rows for all customers plus
  three test campaigns, 0 differences).
