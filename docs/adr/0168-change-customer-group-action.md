# ADR 0168: Changing the customer group is an action for segments and campaigns

## Status

Accepted.

## Context

A segment page could tag its members or give them points, but not move them to another customer group,
which is what prices, taxes and cart rules depend on. Magento can do it only for customers ticked in the
customer list.

## Decision

- `change_customer_group` is an ordinary campaign action, like the other bulk actions. The segment page and
  the campaign builder both offer it.
- It saves each customer through Magento's customer repository, the same way as Magento's own "Assign a
  Customer Group". Other extensions and Ordo's own score rules see the change.
- A customer already in the group is not saved again, so repeating the action costs little.
- The segment page offers it only to an admin who may manage customers in Magento
  (`Magento_Customer::manage`), and the request is refused without that right.

## Alternatives considered

- **One UPDATE for many customers**: thousands of times faster, but nothing that listens to a customer save
  would run, and the customer list would show the old group until it is reindexed.

## Consequences

- Every customer is saved one at a time, about 80 ms each: 13 minutes for 10,000 customers.
  It happens in the background.  Other bulk actions queued later wait for it.
- An admin who may edit campaigns but not customers can still change groups with a campaign, just as they
  can already give coupons and points with one.
