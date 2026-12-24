# ADR 0165: A store can limit the credit limit to chosen payment methods

## Status

Accepted.

## Context

Every unpaid order used up a customer's credit limit, and every order over it was stopped at checkout.
A customer who pays by card at once uses no credit, but was stopped as well.

## Decision

- A setting lists the payment methods the limit applies to. **Nothing selected means every method**, so
  an update changes nothing in a running store.
- The list decides both which unpaid orders count as used credit and which orders can be stopped. The
  warning email, the REST and GraphQL status and the checkout therefore always agree.
- There is one list for all stores: a customer has one limit and one used amount across them.
- A cart without a known payment method is treated as covered, so it can't be used to get around the
  limit.
- A chosen method that was switched off later still counts, because its unpaid orders are still owed.

## Alternatives considered

- **Choosing only what is stopped at checkout**: an unpaid card order would still use up the limit and
  block the next bank transfer.
- **A list per store**: the used amount would differ depending on the store that asks.

## Consequences

- Changing the list changes the used amount of every customer at once, because it is always worked out
  from the orders.
- With a list set, reading the used amount also reads the payment of each of the customer's orders,
  through an index Magento already has.
