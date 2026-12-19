- The Product Performance report opens in a fraction of a second instead of about 14 seconds on
  large stores (500k orders). Purchase counts are now added up in the background every 30 minutes
  (like view counts already were) instead of on every page load, so a new order can take up to 30
  minutes to show. Orders canceled later stop counting at the next run. After upgrading, the first
  runs count the existing order history (about 15 seconds per 500k orders).
