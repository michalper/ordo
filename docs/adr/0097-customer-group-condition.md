# ADR 0097: Customer group campaign/segment condition

## Status

Accepted.

## Context

No registered condition type matched on a customer's Magento customer group, even though it is
the most basic B2B split a store has (Wholesale vs. Retailer vs. General) and the module is
explicitly B2B-oriented. A store could only approximate it by tagging customers by hand.

## Decision

- **New `customer_group_is` condition (`Model\Campaign\Condition\CustomerGroupIs`)**, reading
  `customer_entity.group_id` directly - a flat column, so no EAV walk and no grid-index
  dependency (unlike `country_in`, see ADR 0084, which needs `customer_grid_flat`).
- **One group per condition, picked from a dropdown**, not a comma-separated list of ids like
  `country_in`'s countries. Group ids mean nothing to an admin, while group names do, and the
  Flow editor's existing select widget (`'options'` in `getParamFields()`, as
  `loyalty_tier_at_least` uses) shows names with no new UI code. "Any of several groups" is
  already expressible with the existing "any" condition logic over several of these conditions.
- **Options come from `GroupSourceLoggedInOnlyInterface`**: the guest group ("NOT LOGGED IN",
  id 0) is left out, because a customer record never belongs to it. Group id 0 or a non-numeric
  value fails closed.
- Implements `BulkResolvableConditionInterface`, so segments can use it like any other condition.

## Consequences

- The segment form and the campaign form's raw conditions list (below the Flow canvas) have no
  dedicated field for it, so they take `{"group_id": "2"}` through the generic "Params (JSON)"
  field. This is the same state `country_in` is in today. Giving both a dedicated field in
  those two forms is separate work.
