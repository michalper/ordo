- Ordo's scheduled jobs now run in their own cron group, in a separate process. A long Ordo run
  (a nightly recalculation, a large segment send) no longer delays Magento's own jobs such as
  order confirmation emails and indexers, and Ordo's daily jobs are no longer skipped as "missed"
  when they wait behind another job. Nothing to change if your server runs `bin/magento cron:run`;
  if your crontab lists cron groups explicitly, add `--group=ordo`.
