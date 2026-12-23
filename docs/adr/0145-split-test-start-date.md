# ADR 0145: A split test counts sends from the day its variants last changed

## Status

Accepted.

## Context

The automatic winner compared all sends a campaign ever made per variant key ("A", "B"). Changing
the variants starts a new test with the same keys, so the old test's sends already passed the
minimum sample and the next hourly run declared the old winner again.

## Decision

`ResourceModel\Campaign\Action` stamps `test_started_at` into a split action's params whenever its
variants are new or differ from the saved ones, and keeps the saved date otherwise.
`SplitWinnerCalculator` counts only sends from that date on. A split saved before this change has no
date and goes on counting every send, so running tests are not restarted by the upgrade.

The stamp sits in the resource model because the edit form and the REST API both save through it.

Rejected:

- Letting the hourly job detect the change: it would restart every running test on upgrade and lose
  the sends made between the save and the next run.
- New variant keys for every test: the keys are shown to the admin and used in reports.
- A new column: the winner is already kept in the same params.

## Consequences

- Changing only a weight also starts the count again.
- With a start date, conversion and revenue are read from `ordo_campaign_outcome_log` directly, not
  from the totals of pruned sends. A single test running longer than the log retention (365 days by
  default) therefore counts only the sends still in the log.
