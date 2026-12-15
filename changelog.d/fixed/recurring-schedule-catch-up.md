- Recurring-schedule campaigns whose minute isn't a multiple of 5 (e.g. `7 9 * * *`) never fired,
  and any run was skipped when Magento's cron started late: the 5-minute scan only fired on an
  exact minute match. Each scan now fires the latest matching minute from the last 15 minutes
  that hasn't fired yet; a schedule missed by longer than that is skipped, not replayed hours late.
