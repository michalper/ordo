# ADR 0167: The abandon rate compares views and orders of the same days

## Status

Accepted. Replaces decision 3 of [ADR 0015](0015-product-performance-report.md).

## Context

The abandon rate was `1 - purchases / views` over the two stored totals. They don't measure the same
thing: purchases go back to the store's first order and count units, while views start on the day tracking
was switched on. A store with any history got a negative rate for almost every product, down to thousands
of percent. One customer buying ten units after one view was enough for -900%.

## Decision

- The rate covers the last 7 days: views and orders from the same days. If the oldest known view is
  younger, for example because tracking was just switched on, orders count from that view on.
- It counts orders, not units.
- An order counts for the product the customer viewed. For a configurable product that is the product
  itself, not the chosen variant.
- More orders than views gives 0%, because repeat orders can be placed without opening the product page.
  A product without views in these days has no rate.
- The cron that already updates the report works it out and stores it.

## Alternatives considered

- **Cutting negative values off at 0**: hides the problem. Almost every product would show 0%.
- **Totals that both start today**: no numbers after an update, and every pause in tracking spoils them for
  good. A short window repairs itself.
- **A longer window**: views are deleted after 7 days by default, for privacy.

## Consequences

- The rate can't be worked out from the two totals next to it, so the column and the note above the list
  name the period.
- Visitors who refused tracking are not in the views, so the rate is an estimate and rather too low.
