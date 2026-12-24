# ADR 0164: A segment in use can't be deleted

## Status

Accepted.

## Context

Campaigns, other segments, ad audiences and cart price rules can point at a segment. Deleting it gave
no warning, and whatever pointed at it silently stopped matching anyone.

## Decision

- The segment page, the grid row and the bulk delete refuse to delete a segment that is used, and the
  message lists where it is used.
- Switched-off campaigns and rules count too: they may be switched on again.
- A bulk delete still removes the selected segments nothing uses.
- The check runs when the admin deletes, not while the grid is shown. It reads only campaign, segment,
  ad audience and cart price rule settings, which don't grow with customers or orders.

## Alternatives considered

- **A warning with "delete anyway"**: leaves the broken campaign behind, and the list would have to be
  worked out for every grid row in advance.
- **A foreign key**: most of these places keep the segment id inside JSON.

## Consequences

- Of two selected segments where one uses the other, the used one may need a second delete.
- Code that deletes through the resource model directly is not checked.
