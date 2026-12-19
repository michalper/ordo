- "Recalculate Now" on the Reorder Cycles grid no longer recalculates inside the page request
  (15-19 seconds on a store with 500k orders). It queues the recalculation for a new background
  queue consumer, `ordo.automation.background_job` (started by Magento's cron consumer runner; a
  custom supervisor setup must add it), and the page shows "queued" / "running" and then when it
  finished and how many cycles it recalculated. Clicking again while it is queued or running, or
  within 5 minutes after it finished, does not queue it twice.
