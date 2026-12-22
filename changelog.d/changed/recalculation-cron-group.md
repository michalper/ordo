- Four long recalculations (segment sizes, campaign statistics, the "bought together" index and the
  product feed) run in their own cron group, `ordo_recalculation`, so they no longer hold up
  reminders and campaign steps. If your crontab lists cron groups explicitly, add
  `--group=ordo_recalculation`.
