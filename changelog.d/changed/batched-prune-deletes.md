- The nightly cleanups of old data (visitor events, sent message history, cron run history,
  popups, notifications, survey prompts and segment bulk action records) now delete in small
  batches of 1,000 rows and stop after two minutes per run, continuing the next night. A large
  cleanup no longer locks the table for the whole delete.
