# ADR 0124: Prunes delete in batches through one shared helper

## Status

Accepted.

## Context

AGENTS.md "Performance rules" asks every prune to delete in batches, not in one huge DELETE. All
seven existing prune crons (visitor events, message log, cron run log, segment bulk action
claims, pending popups, notifications, survey prompts) ran one `DELETE ... WHERE <date> < ?` per
condition. On the large-store seed the message log prune deleted 151,644 rows (plus their
open/click events through the cascade) in one 6.8 s statement; a store turning a prune on with
years of history would hold locks on the table for minutes and could run past the cron interval.
More prunes are about to be added for other append-only tables.

## Decision

- One shared service, `Model\Cron\BatchedRowDeleter`, deletes the rows matching a WHERE (same
  array shape as `AdapterInterface::delete()`) in rounds: read up to 1,000 primary keys matching
  the WHERE, delete exactly those by key, repeat until a round finds fewer than 1,000.
- A run has a two-minute budget (`Model\Cron\RunTimeBudget`, the same deadline mechanism as ADR
  0121). When it runs out, the cron stops and logs a warning; the next run deletes the rest,
  because the WHERE still matches it.
- Both prune base classes (`AbstractSingleColumnRetentionPruneCron`,
  `AbstractGracePeriodPruneCron`) delete through it, so every existing prune and every new one
  built on them is batched.

Rejected alternatives:

- `DELETE ... WHERE ... LIMIT 1000` in a loop: Magento's adapter has no LIMIT on `delete()`, so it
  would need hand-written SQL per table, and with statement-based replication MySQL warns that a
  DELETE with LIMIT is unsafe. Reading the keys first gives the same short statements through the
  normal adapter.
- Paging by primary key (`entity_id > last`): not needed, deleted rows never match again, so
  "the first 1,000 matching rows" always moves forward.

## Consequences

- No prune statement touches more than 1,000 rows. On the seed the message log prune now runs 152
  short delete statements (slowest 0.39 s, 9.1 s in total) instead of one 6.8 s DELETE.
- A prune with a large backlog finishes over several daily runs instead of in one long run.
- The id read uses the same WHERE, so it needs the same index as the old DELETE did; the queue
  tables without an index on their date columns (pending popups, notifications, survey prompts,
  cron run log) stay small by design, so scanning them per round is cheap.
