# 0157: Refunded money is not customer spend

## Status

Accepted

## Context

RFM scores, projected customer value and the order total in the customer view added up full order totals. A
customer who bought for 220 and got all of it back still counted as a 220 customer, and could reach the
"best customers" segments and rewards on returned orders.

## Decision

Spend is the order total less `base_total_refunded`, for orders that are not canceled. The three places
share one expression, `RfmCalculator::SPEND_SQL`.

- **Order count and last order date don't change.** The customer did order; a refund doesn't undo that.
- **Campaign revenue doesn't change.** It is what an order brought at the time it was matched to a campaign,
  stored per send. Taking refunds off it needs a decision about late refunds and closed A/B tests.
- **Cost.** The columns are in the same row that was already read. On 500k orders the query for all customers
  takes the same time as before (about 7 s, in the nightly job).

## Consequences

Scores of customers with refunds go down at the first nightly recount after the update, so some of them may
leave segments built on spend.

## Rejected

- Leaving out orders with any refund: one returned item would erase a whole large order.
- Reading credit memos: another join for a number the order row already has.
