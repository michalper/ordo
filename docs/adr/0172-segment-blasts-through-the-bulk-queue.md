# ADR 0172: Segment blasts are sent by the bulk queue consumer

## Status

Accepted. Changes how ADR 0075's blasts are sent, not who gets them.

## Context

The cron job that found the members of a segment also sent the campaign to them, one by one. To keep
cron free for other jobs, a run stopped after 1,000 customers or 4 minutes, and the next one started 5
minutes later. A blast to 50,000 customers took over 4 hours, most of it waiting.

## Decision

- The cron job only checks whether somebody still waits for a blast. If so, it puts one message in the
  bulk queue (ADR 0138).
- The consumer sends to up to 1,000 customers or for 4 minutes, then queues the next message itself while
  customers are left. Other bulk messages get their turn in between.
- The message holds no customers. Each run reads who is left from the segment and from the table of
  customers who already got the campaign, and marks a customer right before sending. So a lost or doubled
  message neither loses nor repeats a send.
- Before every customer the run checks that the campaign is still on. Switched off, it stops there, and the
  others get it once it is on again.
- A lock keeps two runs from working at the same time. It belongs to the database connection, so it is
  free again when a consumer dies, and the next cron run starts over.
- A run that reached nobody although customers are left does not queue the next one. The cron job tries
  again 5 minutes later.
- Triggers caused by a blast, such as an added tag, go to the bulk queue too.

## Alternatives considered

- **All customers in messages, 500 each**: faster to hand over, but they would have to be marked as sent
  when queued. Switching the campaign off and on again would skip everybody still in the queue.
- **A queue of its own**: a store that lists its consumers by hand would stop sending blasts after the
  upgrade until somebody adds the new one.

## Consequences

- The speed of a blast depends only on how fast its actions run.
- With the bulk consumer stopped, blasts are not sent. Before, cron alone was enough. A store that lists
  its consumers by hand needs `ordo.automation.campaign.dispatch_bulk`, as since ADR 0138.
