- Every remaining Ordo admin grid and report (campaigns, segments, RFM, revenue analytics,
  product performance, funnel, cohort, cron run log, admin action log, price watch, push
  subscriptions and the rest - 26 in all) now loads one page of rows at a time and shows a pager.
  They used to load the whole table on every visit, so on a large store the bigger ones (one row
  per order or per customer) were slow or ran out of memory.
- Product Feed Health grid: the Store column no longer declares a store filter that could only
  ever be an empty dropdown.
