# ADR 0148: A campaign started by the score threshold cannot raise it again

## Status

Accepted.

## Context

"Score threshold crossed" was raised only when score rules changed a score. Points added by a
campaign or a bulk action now raise it too. That makes a loop possible: a threshold campaign that
takes points away and gives them back crosses the threshold again, and starts itself without end.
Two threshold campaigns, one taking and one giving points, do the same.

## Decision

`DispatchScoreThresholdCampaigns` puts a flag in the campaign's context. The "Add points" action
does not raise the event when the flag is there. The context is kept for delayed actions, so the
rule holds for the whole campaign.

Rejected:

- A cooldown per customer: needs a new table with its own cleanup, and blocks a real second crossing.
- Checking whether the running campaign listens for the threshold: a campaign can have several
  triggers, and one started by an order should still raise it.

## Consequences

- Points given by a threshold campaign never start another threshold campaign for that crossing.
- Outgoing webhooks of threshold campaigns carry one more field, `_score_threshold_crossed`, in
  their `context`.
- A bulk action that takes many customers over the threshold queues one message per customer who
  crossed it, from the background worker.
