# ADR 0104: Cron and queue health warning in the admin

## Status

Accepted.

## Context

Every Ordo feature depends on Magento's cron (reminders, scans, scheduled actions) and, for
campaign triggers, on the queue consumers. When either stops, Ordo sends nothing and says
nothing. The store owner finds out from a customer or an empty report, often days later.

## Decision

- **Where it shows:** an admin system message (the bar at the top of every admin page, which
  Magento already uses for invalid indexers and outdated caches). The alternatives were a
  dashboard widget, which is only seen by someone who opens the dashboard, and an email alert,
  which would have to be sent by the very cron that has stopped.
- **What it reads:** what Magento already records, not a heartbeat of our own.
  - Cron counts as stopped when no `ordo_automation_*` job finished successfully in 30 minutes.
    Several Ordo jobs run every 5 minutes, so that's six missed runs.
  - The queue counts as stuck when Ordo messages in `queue_message_status` have waited more than
    15 minutes. This works on the database queue driver only. On RabbitMQ the messages aren't in
    the database, so the check never fires there and gives no false alarm.
- **On by default**, with an installation-wide switch to turn it off (System Health), e.g. for a
  development copy that runs without cron on purpose.

## Consequences

- Each admin page load runs two small indexed queries.
- Right after installing, until the first Ordo cron job finishes (at most 5 minutes with cron
  running), the message can show briefly.
