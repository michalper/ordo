# ADR 0138: Bulk campaign triggers have their own queue and consumer

## Status

Accepted.

## Context

ADR 0136 made publishing `tag_added` for many customers cheap (500 customers per message), but the
messages still went to `ordo.automation.campaign.dispatch`, the queue `order_placed` and
`customer_registered` use. One consumer works through it in order. On the large-store seed an
`order_placed` message published right after 5,000 customers were tagged waited about 80 s, with a
campaign that only adds a tag; 50k customers would be over 13 minutes, and longer with a campaign
that sends email. The tags those campaigns added put another 5,000 single messages on the same
queue.

## Decision

- `CampaignDispatchPublisher::publishMany()` publishes to `ordo.automation.campaign.dispatch_bulk`,
  with its own consumer. It runs the same code (`CampaignDispatchConsumer::executeBulk()`).
- Triggers caused by a bulk message's own actions go back to the bulk queue.
- The consumer is started only when there are messages and exits after 2 idle minutes, like the
  audience size one (ADR 0113).

Rejected: several processes of the existing consumer. All of them can be busy with bulk messages at
the same time, so an order still waits. Message priorities: Magento's database queue has none.

## Consequences

- A bulk tag no longer delays triggers of single customers.
- A store that lists its consumers by hand (`cron_consumers_runner/consumers` in `env.php`, or a
  process manager) has to add `ordo.automation.campaign.dispatch_bulk`. By default Magento's cron
  starts every consumer, so nothing has to be done.
- Batches already waiting on the old queue during an upgrade are still handled there.
- A bulk trigger and a single trigger of the same customer may now run at the same time.
