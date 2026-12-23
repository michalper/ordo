# 0156: Start campaigns when a customer joins or leaves a segment

## Status

Accepted

## Context

A campaign could be sent to a whole segment once (`segment_blast`), or check membership when something else
started it. It could not react to the change itself: "a customer has just become a VIP", "a customer has
just dropped out of the regulars".

A recount already works out exactly that. `SegmentMemberStore::replace()` compares the new members with the
stored ones to write only the difference.

## Decision

Two triggers, `segment_joined` and `segment_left`, each with a `segment_id`. After a recount is stored,
`MembershipChangePublisher` puts the difference on the bulk campaign queue, 500 customers per message, only
if an enabled campaign listens for that segment and the segment is switched on.

- **The first count starts nothing.** Saving a segment clears `members_computed_at`, so the count after a
  save has nothing to compare with: a new or changed segment doesn't greet 40,000 customers as new.
- **An edit during a count throws the count away** and starts it again. The conditions are compared before
  the result is stored, with the segment's row locked, so a list for the old conditions is never kept as the
  one to compare the next count with.
- **Which campaigns run** is decided in `CampaignDispatcher`: the cached list of campaigns per trigger also
  holds the segments their triggers name.
- **Joining again starts the campaign again.** Quiet hours and message limits apply as for any campaign.
- **Delay.** The change is seen at the next count, at most about an hour later.
- **At most once.** The change is published after the new list is stored. If the process dies in between,
  those customers are not announced. The other order could announce them twice, and a message can't be
  taken back.

A segment that refers to another segment changes when the other one is edited, and that counts as a change.

## Rejected

- Checking membership on every order, tag or visit: a full evaluation of every segment on the busiest paths.
- A log table of changes with a cron that reads it: one more table to prune for a guarantee of delivery that
  the other triggers don't have either.
