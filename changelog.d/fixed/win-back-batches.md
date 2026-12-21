- Win-back emails: on stores with many inactive customers (for example right after turning
  lifecycle emails on), the daily run no longer loads every customer at once, which could take
  minutes and run out of memory. Customers are handled 500 at a time, each run stops after about
  four minutes, and whoever wasn't reached gets their email on the next run.
