# ADR 0166: Deleting a customer in Magento deletes their Ordo data

## Status

Accepted.

## Context

Deleting a customer in Magento left everything Ordo knew about them: tags, scores, browsing history,
conversations, and the message log with their address. An admin had to erase it separately, and first.

## Decision

- Deleting the customer only notes their id, in the same transaction. An hourly job deletes the data in
  batches, with a time limit per run. The note goes last, so an interrupted run is continued.
- It deletes what an erasure deletes (`Model\Gdpr\CustomerDataTableProvider`), and also what the customer
  refused, which an erasure keeps (ADR 0158): no customer is left to message.
- **Campaign results stay**: sends, orders and revenue credited to campaigns. They hold ids and amounts,
  no address, and the id no longer leads to a person. Otherwise removing old accounts would lower the
  revenue shown for past campaigns.

## Alternatives considered

- **Deleting at once**: about 40 deletes for each customer, inside the admin's request. Magento can
  delete a whole page of customers in one request.
- **Foreign keys to the customer table**: a cascade deletes at once too, and existing stores have
  rows of deleted customers that would stop the key from being added.
- **A nightly search for rows without a customer**: reads every table in full each night.

## Consequences

- The data is there for up to about an hour after the customer is deleted.
- Email open and click counts of past campaigns go down with the message log, which is pruned anyway.
- Data of customers deleted before this version is not found by this job.
