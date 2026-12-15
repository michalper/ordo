- `refund_total_gte` campaign condition - gates an `order_refunded` campaign on the refund's own
  amount (not the order total), e.g. a personal apology only for large refunds. Same base class as
  `cart_subtotal_gte`.
