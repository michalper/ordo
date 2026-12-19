- "Refresh Now" for the shopping feeds (dashboard and Product Feed Health page) no longer makes the
  admin wait while every store's catalog is walked (about 19 seconds for 24,000 products). It queues
  the refresh to run in the background and opens the Product Feed Health page, which shows whether
  it is queued, running or finished, with the result. A refresh that is already queued, running or
  finished in the last five minutes is not started again.
