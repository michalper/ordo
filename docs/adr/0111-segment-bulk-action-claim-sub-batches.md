# ADR 0111: Claim segment bulk action customers in sub-batches

## Status

Accepted.

## Context

A segment bulk action (add a tag, add points) is published as queue messages of up to 500
customers each. The consumer claims every (message, customer) pair in
`ordo_segment_bulk_action_claim` before running the action, so a redelivered message never
applies the action twice to a customer the first attempt already handled. A per-customer failure
removes its own claim, so a redelivery retries that customer.

For performance the claim had been batched into a single SELECT + bulk INSERT for the whole
500-customer message, done before any action ran. A hard crash of the worker (OOM, `kill -9`,
deploy) gets no chance to remove claims, so it left all 500 claimed. Both queue drivers redeliver
such a message (AMQP as soon as the connection drops; the MySQL queue via the
`mysqlmq_clean_messages` cron once an in-progress message is older than
`system/mysqlmq/retry_inprogress_after`, 24 hours by default), but the redelivery found everyone
claimed and did nothing: every customer the crashed attempt never reached was skipped, with
nothing logged.

## Decision

Claim in sub-batches of `SegmentBulkActionConsumer::CLAIM_SUB_BATCH_SIZE` (50) customers, each
one claimed right before its customers are processed. A hard crash can now leave at most one
sub-batch claimed but not (fully) applied; every later sub-batch is processed on redelivery.
Claiming still costs one SELECT + one bulk INSERT per sub-batch, not one query per customer.

## Alternatives considered

- **Claim each customer just before its action (sub-batch of 1).** No customer lost on a
  crash, but one INSERT per customer again, which is what batching removed.
- **A two-state marker (claimed, then applied).** A redelivery could rerun rows claimed but
  not applied. Needs a schema change and one UPDATE per customer, and still double-applies the
  one customer whose action ran but whose marker was not written. More code for a rare crash.

## Consequences

- A hard worker crash may still skip up to 49 customers of the sub-batch in flight (the action
  ran for some of them, not for the rest, and we can't tell which). This is accepted: hard
  crashes are rare and the loss is bounded and small, versus up to 499 before.
- Ordinary per-customer errors are unaffected: they still unclaim and are retried on redelivery.
