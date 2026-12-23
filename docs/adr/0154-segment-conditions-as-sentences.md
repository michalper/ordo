# ADR 0154: The segment form shows conditions as sentences, in its own editor

## Status

Accepted. Replaces the admin UI part of
[ADR 0095](0095-arbitrarily-deep-condition-groups.md); the saved format and the matching stay as they are.

## Context

The segment form used Magento's `dynamicRows`: a table where one row held the type, every possible field
of every type, and rules that hid the ones that didn't apply. Groups were drawn into that table by a
second script. A new condition type needed its fields declared in the form again, and a merchant had to
read a segment as a spreadsheet.

## Decision

An editor of our own, a plain AMD module, replaces the table. It reads its types, fields and options from
`ConditionPool`, so a condition type registered by another module appears in it without any change to the
form. `ConditionSentences` holds a sentence per built-in type ("Spent at least %1 in total"); a type
without one shows its label followed by its fields.

It writes the same rows the table wrote, so saving, importing, exporting and matching are unchanged, and
so are the segments people already have.

One list is still joined by one word, because that is what is saved and matched. Clicking one "and" must
not change the others, so in a list of three or more the click puts its two neighbours in a group of
their own: `a and b and c` becomes `a and [b or c]`. Clicking it again takes the group away.

Rejected:

- A ready-made query builder. The good ones need React or another framework in the admin, a build step
  and a stylesheet to override, and none of them writes conditions as sentences.
- A word saved between every two conditions. `a and b or c` can be read in two ways, and every place that
  matches conditions would have to agree on one.
- Keeping `dynamicRows` and only styling it. The table layout is what made it hard to read.

## Consequences

- The campaign form keeps its own editors.
- A new built-in condition type needs a sentence and a place in the menu of conditions
  (`ConditionMenu`); a unit test fails without them. The menu has its own short names and groups, because
  the Flow editor's names ("Order Frequency Percentile At Least") say little to a merchant.
- Conditions about the order, cart or visitor that started a campaign are not offered, because a segment
  has none of these. A saved segment that has one still shows it, with a note to remove it.
