# ADR 0122: Loyalty points expiry never takes points that are not due yet

## Status

Accepted. Supersedes the expiry rule of ADR 0044 (the rest of ADR 0044 still holds).

## Context

ADR 0044 expired each due earn row "at most its own points, capped at the customer's current
balance". The cap only stopped the balance going negative; it did not stop expiry from taking
points earned recently. Example: earn 100 in January, redeem 100 in February, earn 50 in
December. In January next year the January row is due, the balance is 50, so the rule expired
50 - the fresh December points - although the January points had already been spent.

The cron also read every due earn row of every customer into memory at once, ran a separate
insert and update per row with no transaction, and did not take the lock redemption uses, so a
redemption could interleave with an expiry of the same customer. On a seeded large store
(about 236,000 due rows) it ran for more than 40 minutes.

## Decision

- **Redemptions consume the oldest points first, so the not-yet-due earn rows are always the
  last points left.** For each customer: expirable = current balance minus the points of earn
  rows that are not due yet (and not expired), never below zero. That amount is expired from the
  due rows, oldest first, each row at most its own points; every due row is marked expired. This
  gives the same result as tracking which earn rows each redemption used, without a new table
  or column, because the ledger already holds everything needed.
- **One customer at a time, under the redemption lock and in one transaction.** The same named
  lock `redeem()` takes, so a redemption waits for the expiry and the other way round; the
  expiry rows and the "expired" marks commit together. A customer whose lock is busy, or whose
  expiry fails, is logged, rolled back and left for the next run; the others continue.
- **Paged reading.** The cron reads due rows a page at a time (1,000) by the existing
  type/expired_at/created_at index, only to find customers; each customer on a page is finished
  completely, so the page query moves on by itself.

Rejected: a lot-tracking table recording which earn rows each redemption used. It is exact for
partial refunds and manual corrections too, but needs a migration, backfill for existing
ledgers and changes in every place that writes the ledger, for no difference in the cases the
module produces today.

## Consequences

- Fresh points are never expired; already spent old points expire nothing.
- A customer with a negative or zero expirable amount just gets their due rows marked, with no
  expiry entry - same as before when the balance was zero.
