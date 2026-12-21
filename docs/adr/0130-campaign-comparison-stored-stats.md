# ADR 0130: Campaign comparison report reads stored per-campaign totals

## Status

Accepted.

## Context

The campaign comparison report grid built its sent, converted, revenue and average-CLV columns by
grouping all of `ordo_campaign_outcome_log` and `ordo_campaign_attribution` by campaign on every
load, once for the row count and once for the page. The outcome log grows with every message sent.
With ~900k outcome rows and 200k attribution rows on the large-store seed, a load took ~8.4 s
(count 5.8 s + page 2.6 s), in an admin HTTP request.

## Decision

`ordo_campaign_stats` holds one row of totals per campaign. `Cron\RefreshCampaignStats` runs hourly
and recounts campaigns one by one, the ones recounted longest ago first, within a 4-minute budget.
Each recount (`Model\Campaign\CampaignStatsCounter`) queries only that campaign's rows through the
`campaign_id` indexes. Definitions are unchanged from the live version. The grid joins the table.

Measured on the same seed: grid ~2 ms per load with identical rows; the recount of 18 campaigns with
~50k sends each takes 3.6 s.

## Alternatives considered

- **Cache the live query for a short time** (what the dashboard does with 60 s). Every load after
  expiry still pays the full seconds, and sorting or filtering makes another cache entry.
- **Maintain counters on every send and conversion.** Exact and instant, but adds writes on the
  send path and a second source of truth to keep in step with prunes and GDPR erasure.

## Consequences

- Totals can be up to about an hour old; a new campaign shows zeros until its first recount.
- Campaign rows are deleted with the campaign (foreign key, cascade).
- The dashboard's all-campaign summary still aggregates the outcome log live behind its 60 s cache
  (~1 s on the same seed); out of scope here.
