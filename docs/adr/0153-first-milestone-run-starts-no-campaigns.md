# ADR 0153: The first loyalty milestones run starts no campaigns

## Status

Accepted.

## Context

`Cron\TagLoyaltyMilestones` tags every customer who has reached a milestone. On the first run after the
feature is switched on that is nearly the whole customer base, and each new tag started the campaigns
that listen for it: a shop with years of orders would congratulate everyone on their first order on the
same night.

## Decision

The first run adds the tags without the event that starts campaigns. A flag (`FlagManager`) says whether
it has begun and whether it has finished, so a first run that breaks off is also finished in silence.
A shop that already has milestone tags and no flag had its first run before this change.

Rejected:

- Announcing only the highest milestone of each customer: still one message to everyone.
- Announcing only recent milestones: the date a customer reached one is not stored, and working it out
  for the loyalty tiers means replaying the points history.
- Treating a milestone nobody has yet as a first run: the first customer of a new shop to place a fifth
  order would never be congratulated.

## Consequences

- Campaigns that check the "Has Tag" condition see all customers from the first run on.
- There is one flag for the shop. Switching the feature on later for a second store view announces the
  old milestones of that store's customers.
