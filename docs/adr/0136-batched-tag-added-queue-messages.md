# ADR 0136: Bulk tag adds publish `tag_added` in batches of 500 customers per queue message

## Status

Accepted.

## Context

`CustomerTagManager`'s bulk adds (`addTagToCustomers()`, `syncTagForSet()`, ADR 0133) write the
tag in one INSERT per 1000 customers, but still fired `ordo_customer_tag_added` once per customer.
Its observer publishes one campaign-dispatch queue message per event. On the DB queue a publish
costs ~11 ms, so tagging 50k customers while a campaign listens for `tag_added` spent ~8 minutes
publishing, inside the cron or admin action that did the tagging.

## Decision

- The bulk adds fire one `ordo_customer_tags_added` event per chunk, with `customer_ids` and `tag`.
  Single adds (`addTag()`, `addTags()`, `addTagIfAbsent()`) still fire `ordo_customer_tag_added`
  per customer, unchanged.
- `DispatchBulkTagAddedCampaigns` turns it into `CampaignDispatchPublisher::publishMany()`: one
  message per 500 customers, `{"trigger_event", "contexts": [...]}` on the same topic.
- `CampaignDispatchConsumer` dispatches each context of such a message on its own, with the same
  chained-publish guard and flush as a single message. A context that fails is dead-lettered as a
  single-context message, so retrying it re-runs only that customer.

## Consequences

- 50,027 customers tagged in 1.5 s with a listening campaign (was ~8 minutes), 101 queue messages
  instead of 50,027. One message (500 customers) took 4 s to consume on the test store.
- A third-party observer of `ordo_customer_tag_added` no longer sees bulk-added tags; it has to
  observe `ordo_customer_tags_added` as well.
- A message now carries up to 500 dispatches, so one consumer message takes longer; the work per
  customer is the same.
