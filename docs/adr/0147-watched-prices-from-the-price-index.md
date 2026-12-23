# ADR 0147: Price drop alerts read prices from Magento's price index

## Status

Accepted.

## Context

The price drop scan asked each product for its final price inside a cron, where there is no customer
and no storefront. Catalog price rules and customer group prices were left out, so a sale made with
a catalog price rule never sent an alert. The price stored when a customer subscribed was read on the
storefront, so the two prices could also differ for no reason the customer would see.

## Decision

- `WatchedPriceReader` reads `catalog_product_index_price` for the watcher's customer group and
  website. A guest's store is not stored with the watch, so a guest gets the "not logged in" price of
  the default store's website. One batch takes one query for the customers and one for the prices.
- Subscribing and scanning use the same reader.
- A product without a price in the index (disabled, or hidden while out of stock) keeps its known
  price until it has one again.
- At the upgrade the known price of every waiting watch is cleared. The next scan records the new
  price without sending anything. The same happens when a guest's watch moves to their account.

Rejected:

- Setting the group and website on each product and calling `getFinalPrice()`: needs the products
  loaded once per website, and a configurable product still reads its variants' rule prices for the
  current session, not for the watcher.
- Joining `catalogrule_product_price` onto the base price: repeats Magento's own price rules (special
  price dates, group prices, configurable products) in this module.
- Keeping the old known prices at the upgrade: a rule running for months would be announced to
  everybody as a new price drop.

## Consequences

- An alert waits for the price index. With "Update by Schedule" that is about a minute.
- For configurable, grouped and bundle products the price is the lowest one, as shown in the catalog.
- A price that drops between the last scan before the upgrade and the first one after it is missed.
- A customer moved to a group with lower prices gets an alert: their price did drop.
