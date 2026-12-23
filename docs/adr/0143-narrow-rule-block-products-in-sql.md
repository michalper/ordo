# ADR 0143: A rule-based product block narrows the catalog in SQL, the rule still decides

## Status

Accepted.

## Context

A product feed content block can show products matching a cart price rule. Magento can only check
such a rule one product at a time, so `RuleProductLister` examined the first 2,000 products and
stopped. On a larger catalog a rule about newer products showed an empty block.

## Decision

- `RuleCandidateFilter` adds SQL filters for the conditions it can express exactly: SKU, category
  (with subcategories), attribute set, and text or single-choice attributes, with "is" and "is one
  of", joined by "ALL".
- Every other condition is skipped, so the SQL never drops a product the rule would accept. The rule
  checks each remaining product as before, up to 2,000 of them.

Rejected:

- Checking the whole catalog: about 0.4 s per 2,000 products, inside a page view or an email send.
- Magento's own `Rule\Model\Condition\Sql\Builder`: built for the Products widget's conditions. It
  ignores values inherited from the default store view and fails on cart item attributes.
- A nightly stored list per block: a new table and a delay after every rule edit, for a case the
  filter already covers.

## Consequences

- Rules made only of other conditions (a price, "is not", a multiselect, "ANY of" several) still see
  the first 2,000 products. Such rules usually match many products, so four are found early.
- Products are now read in ID order, so pages can't repeat or skip any.
