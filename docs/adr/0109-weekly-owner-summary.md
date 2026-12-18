# ADR 0109: Weekly summary email for the store owner

## Status

Accepted.

## Context

Ordo's results live on several admin screens (campaign comparison, funnel, anomaly alerts,
health warning). A store owner who doesn't open the admin every week doesn't see whether Ordo is
earning anything, or that something stopped.

## Decision

- **One email every Monday at 07:00**, off by default (it emails someone, so the owner opts in),
  to a configured address or, when empty, the store's General Contact email. Default scope only:
  one owner, one summary for the whole install.
- **Numbers come from `CampaignOutcomeLogger::getStatsForWindow()`**: messages sent, orders
  placed after a message, and their revenue, for the last 7 days, holdout rows excluded. This is
  the same first-plausible-match attribution the campaign comparison grid and the anomaly check
  already use, so the email agrees with what the owner sees in the admin.
- **Best campaign** = the most revenue in the week. **Weakest** = the lowest conversion rate among
  campaigns with at least 20 sends, named only when at least two campaigns qualify; below 20
  sends, one order more or less decides the ranking.
- **Alerts** = anomaly alerts recorded in the week, plus queued campaign work stuck right now.
- **Sent even in a quiet week**: "nothing was sent" is the thing the owner most needs to hear.

## Alternatives considered

- **Revenue from the multi-touch attribution table** (`ordo_campaign_attribution`). Rejected for
  this email: it is filled by a separate cron and only from click-throughs, so it would disagree
  with the campaign comparison grid, and it is empty when that cron is off.
- **A per-store-view summary.** Rejected: one owner per install is the common case, and summing
  `base_grand_total` already gives one currency for the whole install.

## Consequences

- Revenue is shown in the default base currency. An install whose websites use different base
  currencies gets a mixed sum, the same limitation the campaign reports have.
- "Orders after a message" is not exact attribution: an order counts once the customer ordered
  after any send of that campaign within the lookback, as everywhere else in Ordo.
