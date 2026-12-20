# ADR 0121: Per-run limits for the dispatch, retry and resume crons

## Status

Accepted.

## Context

AGENTS.md "Performance rules" asks every cron run to have a cap and to finish well inside its
schedule interval. Three groups of crons did not:

- The trigger-row dispatch crons (segment blast every 5 minutes, customer inactive and customer
  anniversary once a day) dispatched every qualifying customer in one run. Each dispatch runs the
  campaign's actions inline. On the large-store seed a customer-inactive trigger matched 41,953
  customers: one run took 226 s with a dispatch that does nothing; with a provider answering in
  250 ms it would take about 3 hours.
- The retry crons (failed campaign actions, message sends, push sends; every 10 minutes) loaded
  every due row at once and retried all of them, even when the provider behind them was down -
  3,000 failed SMS meant 3,000 calls to a dead provider in one run.
- The scheduled-action resume cron (every 5 minutes) was capped at 10,000 rows per run, which at
  50 ms per resumed action is 500 s - longer than its interval.

## Decision

- A shared, stateless `Model\Cron\RunTimeBudget` gives a run a deadline; all three groups stop
  once they have run for 240 s, leaving unclaimed rows for the next run.
- Trigger-row dispatch crons also stop after 1,000 dispatched customers per run. Their claims
  already make the next run continue where this one stopped.
- Because a daily run can now stop early, customer inactive runs hourly from 04:00 to 23:00 and
  customer anniversary hourly from 05:00 to 23:00, instead of once at 04:00 / 05:00. Without that,
  anniversary customers not reached by the first run would be skipped for the year (the
  candidates are "today's" anniversaries), and inactive customers would wait a day per 1,000. The
  first run of the day is still at the old time, and nothing is sent at night.
- Retry crons read due rows 200 at a time by primary key (keyset paging), not all at once and not
  ordered by next retry time: a row skipped in this run stays due, so re-reading "the first page"
  could return it forever, while paging by id always moves on.
- A retry cron stops retrying a channel for the rest of the run after 10 failures in a row from
  it. A channel is the provider a row goes to: for message sends the action type (email, SMS,
  WhatsApp), so an SMS outage does not stop email retries; the campaign-action and push retry
  crons have one channel each.

## Consequences

- No run of these crons takes much longer than 4 minutes, whatever the backlog.
- A large first-time audience (inactive customers, a big segment) goes out over several runs:
  about 1,000 customers per run, so 20,000 a day for customer inactive and 12,000 an hour for a
  segment blast.
- The hourly inactive and anniversary runs repeat their candidate query (7.5 s and 5 s on the
  seed) up to 20 times a day; claims make the repeats send nothing twice.
- When a provider is down, its rows are re-attempted 10 at a time per run instead of all at once;
  each failed attempt still counts toward the row's own retry limit.
