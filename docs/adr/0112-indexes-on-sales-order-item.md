# ADR 0112: Add sku and product_id indexes to the core sales_order_item table

## Status

Accepted.

## Context

The purchased-SKU and purchased-category conditions resolve a segment by joining `sales_order`
to `sales_order_item` and filtering on `sales_order_item.sku` or `sales_order_item.product_id`
(`Model\Purchase\PurchasedProductResolver`). Magento_Sales indexes that table only on its
primary key, `order_id` and `store_id`, so every resolution scanned every order line - about
1.5 million rows at 500 thousand orders - and segments are resolved by the hourly audience-size
cron, the segment blast check every 5 minutes, and on demand from the admin Refresh button.

This is the first time the module changes a table it does not own.

## Decision

Declare two plain btree indexes, `SALES_ORDER_ITEM_SKU` (`sku`) and `SALES_ORDER_ITEM_PRODUCT_ID`
(`product_id`), on `sales_order_item` in this module's `etc/db_schema.xml`. The declaration gives
only the table name and its `sales` resource (Magento_Sales is already in the module sequence),
no comment, engine or column, so the core definition is left as is; setup:upgrade issues a single
`ALTER TABLE ... ADD INDEX, ADD INDEX`. Names follow Magento's own convention and do not collide
with any core index on 2.4.8/2.4.9.

Measured on 1 million order lines / 300 thousand orders (MySQL 8.0): the bulk SKU query went
from about 0.4 s to under 2 ms and the bulk category query (20 products) from 1.2-1.7 s to about
40 ms. The ALTER took about 6 s and did not block writes (MySQL's default in-place index build).

## Alternatives considered

- **A module-owned lookup table** (customer, sku, product_id) kept in sync from order saves. Much
  more code, a backfill for existing orders, and a second source of truth that can drift; the
  index gives the same lookups for free.
- **Leave it.** The scan cost grows with order history and runs every few minutes.

## Consequences

- Every order line insert maintains two more small indexes - negligible next to the rest of the
  order save.
- The module has no uninstall routine; like its own tables, the indexes stay if the module is
  removed. They are harmless and can be dropped by hand.
- A future core index on the same column would be a duplicate; worth re-checking on Magento
  upgrades.
