- `cart_subtotal_gte` campaign condition - gates a `cart_abandoned`/`checkout_abandoned` campaign
  on the abandoned cart's subtotal, which both triggers already passed but nothing read. Lets a
  store run value tiers (e.g. a bigger coupon only above a given subtotal). Shares its logic with
  `order_total_gte` via `AbstractContextAmountAtLeast`.
