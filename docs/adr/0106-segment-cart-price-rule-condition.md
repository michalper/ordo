# ADR 0106: Ordo segments as a cart price rule condition

## Status

Accepted.

## Context

A store wanted to give a discount to one Ordo segment (VIPs, lapsed customers, a lead-score
band) without a campaign generating coupons for it. Magento's cart price rules can only target
customer groups, which a segment isn't.

## Decision

- **A condition in Magento's own cart price rule editor**, "Customer is in Ordo segment" with
  "is" / "is not", added through Magento's own hook for extra rule conditions
  (`salesrule_rule_condition_combine`). No Ordo-side rule screen, no plugin on Magento's rule
  validation: the rule stays a normal Magento rule that works on the storefront, REST and GraphQL.
- **Membership is evaluated live**, with the same `SegmentMatcher` the `in_segment` campaign
  condition uses, and remembered for the rest of the request (totals are collected several times
  per request). The alternative was a precomputed membership table refreshed by cron. That's
  faster at checkout but can be hours stale, so a customer who just qualified wouldn't get the
  discount the segment page says they should. Checkout runs the same evaluation a campaign
  already runs on every trigger, so live is fine at the sizes Ordo targets.
- **A guest is never in a segment.** Segments are sets of customer accounts. "is in" never gives
  a guest the discount, "is not in" always does.

## Consequences

- A segment with expensive conditions slows down totals collection for carts of signed-in
  customers whenever a rule uses it. If that shows up in practice, a cached membership table is
  the follow-up, behind the same condition.
- A disabled segment is still evaluated, the same as the `in_segment` campaign condition does
  today.
