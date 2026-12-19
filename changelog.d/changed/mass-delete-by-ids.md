- Deleting rows in bulk from the Message Log, Reorder Cycles, Price Watch Subscriptions and Push
  Subscriptions grids no longer loads and deletes every selected row one by one. The selection is
  deleted by id in batches of 1,000, so "select all" on a big table works: 300,000 message log
  entries (and their open/click records) are now deleted in about 26 seconds instead of the page
  running out of memory and deleting nothing.
