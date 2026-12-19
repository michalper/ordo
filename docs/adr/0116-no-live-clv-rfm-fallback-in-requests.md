# ADR 0116: No live CLV/RFM computation inside requests before the first cron run

## Status

Accepted.

## Context

CLV scores and RFM percentiles are precomputed by nightly crons (`Cron\RecomputeClvScores`,
`Cron\RecomputeRfmScores`) into `ordo_customer_clv_score` / `ordo_customer_rfm_score`. Until the
first run those tables are empty, and two readers fell back to computing everything live:

- the dashboard's "Average projected CLV" computed every customer's CLV (20-27 s per dashboard
  load on the large-store seed, every load, because the in-memory cache dies with the request);
- the single-customer percentile lookup (`RfmCalculator::getPercentileRanksForCustomer()`) ranked
  the whole customer base. It runs inside requests: the Customer 360 page (8-10 s on the seed),
  and any per-customer segment check made while serving a page - cart price rules with a segment
  condition, the GraphQL "my segments" query, personalised content.

A fresh install hits this on the first visit, before the nightly cron has had a chance to run.
AGENTS.md "Performance rules" says no work that grows with store data inside a request.

## Decision

- `ClvCalculator::getAverageClvScore()` returns null when the table is empty; the dashboard shows
  "Not calculated yet" with a note that the nightly CLV job fills it in.
- `RfmCalculator::getPercentileRanksForCustomer()` returns null when the customer has no stored
  row, including when the table is empty. Customer 360 already shows "Not yet computed" for that,
  and a percentile condition already treats "no rank" as not satisfied.
- The set-level readers (`getClvScores()`, `getPercentileRanks()`) keep their live fallback: they
  are only used by crons and queue consumers (segment resolving, campaign conditions over a
  segment), where a one-off long run before the first nightly cron is acceptable.

## Consequences

- Between install and the first nightly run (at most a day), a percentile condition checked for a
  single customer (campaign dispatch, cart price rule, content personalisation) does not match
  anyone, where it used to match after a live ranking. Conservative: a condition that cannot be
  evaluated cheaply fails closed, the same as an unknown condition type.
- The dashboard CLV card shows no number until the first nightly run.

## Alternatives considered

- **Cache the live result for longer**: still one 20+ s request per cache lifetime, and the first
  visit on a fresh install is exactly the slow one.
- **Queue a one-off recompute on first visit**: more moving parts for a state that lasts at most
  one night; the nightly cron already does it.
- **Keep the live fallback only for queue consumers** (pass a flag through the condition API):
  the condition classes do not know whether they run in a request or a consumer, and threading
  that through every caller is a wider change than the problem warrants.
