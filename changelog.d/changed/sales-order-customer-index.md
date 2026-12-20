- Faster per-customer order lookups on stores with many orders: inactive customers, customer
  anniversaries, lifetime value and the abandonment reminders now read a new index on the orders
  table instead of every order. On a store with 500,000 orders these lookups went from 0.8-4
  seconds to under 0.2 seconds each run.
