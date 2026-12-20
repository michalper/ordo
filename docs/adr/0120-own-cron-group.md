# ADR 0120: Ordo cron jobs run in their own cron group

## Status

Accepted.

## Context

All Ordo cron jobs (52 of them: senders, dispatchers, nightly recalculations, prunes) were
declared in Magento's `default` cron group, next to Magento's own jobs - asynchronous order
emails, the newsletter queue, indexer jobs. Magento runs the jobs of one group one after another
in a single process. On a large store one long Ordo run (a nightly recalculation, a segment
blast, a backlog of retries) therefore held up the core jobs behind it, and the `default`
group's 15-minute `schedule_lifetime` marked any job that waited longer than that as `missed` -
including Ordo's own daily jobs, which then did not run until the next day.

## Decision

- `etc/cron_groups.xml` declares an `ordo` group with `use_separate_process` = 1, and every job
  in `etc/crontab.xml` moves to it. `bin/magento cron:run` (what every store already runs every
  minute) starts a separate background process for the group, so Ordo's jobs and Magento's run
  side by side.
- All jobs move, including the cheap prunes. Keeping a few in `default` would save nothing
  measurable and would leave two places to look; one group is simpler to reason about.
- `schedule_lifetime` is 60 minutes instead of the default 15: a daily job that waits behind
  another Ordo job still runs that day. Everything else keeps Magento's default values
  (generate every 15 min, 20 min ahead, history kept 60 min / 3 days for failures).

## Consequences

- Merchants need no change: `cron:run` runs all groups. A store that runs groups explicitly
  (`cron:run --group=default` in its crontab) must add `--group=ordo`, or Ordo's jobs stop
  running - a deployment note in the release.
- Ordo jobs no longer slow down order emails or indexers, and a slow core job no longer delays
  Ordo.
- Within the `ordo` group, jobs still run one after another, so the per-run caps and time
  budgets on each cron still matter.
- With a 60-minute lifetime a stalled group can catch up on up to an hour of pending runs of a
  5-minute job one after another. Each run finds little or nothing left to do (claims), so that
  is cheap.
- Tests that force a job with `cron:run --group=ordo` add
  `--bootstrap=standaloneProcessStarted=1` so the group runs inline instead of in the
  background, and the test waits for it.
