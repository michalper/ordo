# ADR 0140: Coupon and points expiry reminders go through the bulk queue

## Status

Accepted.

## Context

`SendCouponExpiringReminders` and `SendLoyaltyPointsExpiringReminders` ran every matching campaign
inside the cron, one customer at a time. A mass coupon campaign or a busy points programme makes
thousands of rows due on the same day, so one run could hold up the whole cron group.

A time limit, as in the abandoned cart crons, does not fit: the points cron runs once a day and
both reminders have a deadline, so customers left for a later run could miss theirs.

## Decision

- Both crons claim the due rows in batches of 500 and publish each batch with
  `CampaignDispatchPublisher::publishMany()`. The bulk consumer (ADR 0138) runs the campaigns.
- If publishing fails, the claims of that batch are released and the next run tries again.
- With no enabled campaign on the trigger, nothing is read or claimed (same as ADR 0135).

## Consequences

- The crons only write claims and messages, so they stay short however many rows are due.
- A crash between claiming and publishing loses the reminders of at most one batch, before it was
  one customer. Reminding nobody twice still comes first.
- A campaign that fails for a customer is logged by the consumer and not retried; the claim stays.
- A store that lists its consumers by hand needs `ordo.automation.campaign.dispatch_bulk`.
