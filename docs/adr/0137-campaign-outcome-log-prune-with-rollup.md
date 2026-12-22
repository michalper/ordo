# ADR 0137: Prune old non-converting campaign sends into a per-campaign rollup

## Status

Accepted.

## Context

`ordo_campaign_outcome_log` gets one row per campaign send and was never pruned. On a large store
that is millions of rows a year. The dashboard summary aggregates it live (~1 s at ~900k rows,
behind a 60 s cache), and all-time campaign totals, split-test results and the hourly campaign
stats recount all read it. Deleting rows outright would change those totals.

## Decision

- `Cron\PruneCampaignOutcomeLog` (nightly) deletes rows older than the retention that never
  converted (`acted_at IS NULL`). Converted rows are kept: the revenue report, the customer card
  and attribution read them per order and per customer.
- Before deleting, each batch's rows are counted into `ordo_campaign_outcome_rollup`, one row per
  campaign, variant and holdout flag. Count and delete run in one transaction with the batch's rows
  locked (`SELECT ... FOR UPDATE`), so a send is never counted twice or lost.
- The all-time reads add the rollup: `CampaignOutcomeLogger::getStats()` (per variant, non-holdout),
  `getHoldoutStats()` (holdout) and `CampaignStatsCounter::recount()` (all). Pruned rows never
  converted, so they only add to "sent".
- Retention is an admin setting (System Health), default 365 days, at least 90. The floor keeps
  every pruned row well past the 30-day window in which an order can still be credited to a send,
  and past the date windows the weekly summary and the anomaly alerts read with their defaults.
- No foreign key from the rollup to `ordo_campaign`: the log has none either, and rows of a deleted
  campaign must still be prunable.

## Alternatives considered

- **Delete everything older than the retention.** Simplest, but all-time totals and split-test
  verdicts would shrink to the retention window, and old orders would lose their campaign in the
  revenue report.
- **Don't prune.** Reads are indexed or cached today, but the table grows without bound, against
  the rule that every append-only table has a prune.

## Consequences

- Measured on the test store: 285,000 of 300,000 sends older than a year pruned in 13 s; all-time
  stats per variant, holdout stats and the campaign stats table were identical before and after.
- Windowed reads (weekly summary, anomaly alerts) are not rollup-aware. An anomaly lookback set so
  long that its baseline reaches past the retention would undercount sends in that baseline.
- The customer card no longer lists old sends that never converted; conversions stay.

## Extended to reminder sends (2026-12-22)

`ordo_trigger_outcome_log`, the same kind of log for the five cron-driven reminders, is pruned the
same way by `Cron\PruneTriggerOutcomeLog` into `ordo_trigger_outcome_rollup` (one row per trigger).
Both crons share `Cron\AbstractPruneOutcomeLog` and the same retention setting: a second setting
would be one more number to keep in step for no practical gain. `TriggerOutcomeLogger::getStats()`,
the log's only all-time read, adds the rollup.
