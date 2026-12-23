# ADR 0144: Saving a campaign updates its actions by ID

## Status

Accepted.

## Context

Saving a campaign deleted all its actions and inserted them again. A customer waiting for a delayed
step is a row in `ordo_campaign_scheduled_action` with a cascading foreign key to that action, so
every save, even a rename, silently dropped everyone who was waiting.

## Decision

The edit form and the Flow canvas carry each saved action's ID (`action_id`). A save updates the
actions the form still contains, inserts rows without a known ID and deletes the actions that are
gone. Customers waiting for a deleted step are dropped with it, as before.

Rejected:

- Matching rows by position or by content: removing or moving a step would attach the customers
  waiting for one message to another one.
- Dropping the foreign key and pointing the waiting rows at a step number: the same mix-up, plus
  orphaned rows to clean up.

## Consequences

- A customer who waits for an edited step gets the edited version.
- A caller that posts actions without `action_id` still replaces them all, as before.
- Triggers and conditions are still deleted and re-inserted: nothing points at their rows.
