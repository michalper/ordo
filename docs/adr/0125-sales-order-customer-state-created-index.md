# ADR 0125: Add a customer, state, created_at index to the core sales_order table

## Status

Accepted.

## Context

Several Ordo jobs look up orders per customer: the last order of every customer (customer
inactive trigger, inactive tagging), the first order of every customer (anniversary trigger,
CLV), and "has this customer ordered since the cart was created" (checkout, browse and wishlist
abandonment). Most of them also skip canceled orders. Magento_Sales indexes `sales_order` on
`customer_id` alone, so each of these reads every order row of every customer from the table.
On the large-store seed (500,000 orders) the last-order query of the customer inactive trigger
took 4.0 s, and each of the others 0.8-2.5 s, every run.

ADR 0112 already set the pattern for adding an index to a core table from this module.

## Decision

Declare one btree index, `SALES_ORDER_CUSTOMER_ID_STATE_CREATED_AT` (`customer_id`, `state`,
`created_at`), on `sales_order` in this module's `etc/db_schema.xml`, the same way as the
`sales_order_item` indexes in ADR 0112 (table name and `sales` resource only).

The column order was chosen by measurement on the seed, against the alternative of
(`customer_id`, `created_at`):

| Query | core `customer_id` | (`customer_id`, `created_at`) | (`customer_id`, `state`, `created_at`) |
| --- | --- | --- | --- |
| Last non-canceled order per customer (inactive trigger) | 2.56 s | 2.45 s | 0.15 s |
| Last order per customer (inactive tagging) | 2.45 s | 0.13 s | 0.13 s |
| First order per customer (anniversary) | 2.45 s | 0.03 s | 0.07 s |
| First non-canceled order per customer (CLV) | 2.50 s | 2.46 s | 0.08 s |
| Ordered since the cart was created (abandonment) | 0.77 s | 0.07 s | 0.05 s |

With `state` in the index every one of these reads only the index, never the order rows; without
it the queries that skip canceled orders still read every row.

## Alternatives considered

- **(`customer_id`, `created_at`)**: as the table shows, no help for the queries that skip
  canceled orders, which are the most frequent (the inactive trigger runs hourly).
- **A module-owned table of first and last order per customer**, kept up to date from order
  saves. More code, a backfill, and a second source of truth; with the index the per-run
  aggregate already takes a fraction of a second.

## Consequences

- Adding the index runs one `ALTER TABLE sales_order ADD INDEX`. On the seed it took 2.1 s and
  an order update issued meanwhile completed in 0.2 s (MySQL 8 builds the index in place without
  blocking writes). On a store with millions of orders expect proportionally longer; it is a
  deployment note, not a blocker.
- Every order insert maintains one more small index.
- The core `SALES_ORDER_CUSTOMER_ID` index becomes a prefix of this one; it is core-owned, so it
  stays.
- Same as ADR 0112: no uninstall routine, and a future core index on the same columns would be a
  duplicate.
