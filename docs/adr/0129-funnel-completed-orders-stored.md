# ADR 0129: Funnel report stores the completed-order stage instead of joining orders live

## Status

Accepted. Changes the "join sales_order live" part of ADR 0031.

## Context

ADR 0031 kept the last funnel stage, distinct customers with a non-canceled order per day, out
of `ordo_funnel_daily_stats`: `sales_order` is never pruned, so the report grid joined it live.
That join grouped the whole order history by day on every grid load, in the row count query too.
On the large-store seed (500k orders) each query took 0.5-1.3 s, and sorting by the column up to
4 s; it grows with the order history, in an admin HTTP request.

## Decision

`ordo_funnel_daily_stats.completed_order_visitors` stores the count. `Cron\CalculateFunnelMetrics`
recounts the last 30 days on every run (one GROUP BY over that range of the `created_at` index,
written back with UPDATE ... JOIN), and a data patch counts every older day once on upgrade.
The grid reads the column like the other stages.

Measured on the same seed: grid queries ~1 ms; the daily recount ~0.2 s; the one-time backfill
~0.4 s.

## Alternatives considered

- **A per-row subquery over the day's orders.** Only the shown days would be counted, but MySQL
  re-plans it for each row ("range checked for each record") and took ~140 ms per day; sorting by
  the column counts every day (52 s for a year).
- **Limit the live join to the days in the stats table.** Still grows with the history and still
  runs twice per load.

## Consequences

- An order canceled more than 30 days after it was placed still counts on its day. Same
  settle-window trade-off the visitor stages already make (ADR 0031).
- Same scope as before: registered customers only, canceled orders excluded.
