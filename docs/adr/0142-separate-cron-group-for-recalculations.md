# ADR 0142: Long recalculations run in a second cron group

## Status

Accepted. Extends ADR 0120, which put every Ordo job in one group.

## Context

Magento runs the jobs of one cron group one after another. ADR 0120 separated Ordo's jobs from
Magento's, but inside the `ordo` group a long recalculation still holds up everything behind it.
The "bought together" index alone uses its full 4-minute budget every hour, so for those minutes
no delayed campaign step, scheduled campaign, retry or cart reminder runs. The hourly segment
recount has no run limit at all, and the campaign statistics may take another 4 minutes.

## Decision

`etc/cron_groups.xml` declares a second group, `ordo_recalculation`, with the same settings and its
own process. Four jobs move to it: segment audience sizes, campaign statistics, the "bought
together" index and the product feed. They have three things in common: they can take minutes, they
send nothing to customers, and no other job needs them to have finished first.

Everything else stays in `ordo`, including the nightly score recalculations (seconds each, and
later nightly jobs read their results) and the best-seller ranking, which updates the same sales
totals as the product performance job and must not run at the same time as it.

## Alternatives considered

- **Move every recalculation and prune.** Gains little, as those take seconds, and gives up the
  ordering between nightly jobs that one group guarantees.
- **Rest between "bought together" cycles.** Frees the group for part of the day only, makes
  recommendations older, and does nothing about the other three jobs.
- **Spread the start times.** A job that is still running delays the next one whatever minute it
  was planned for.

## Consequences

- Merchants whose crontab runs `cron:run` need no change. A store that lists groups explicitly must
  add `--group=ordo_recalculation`.
- One more PHP process runs at times, and one recalculation can now run next to a sender. Both
  already happen today, because the admin "recalculate" buttons use the queue.
- A new job goes to `ordo` unless it meets all three conditions above.
