- Segment bulk actions (add a tag, add points) no longer skip most of a batch after the
  background worker is killed mid-run (out of memory, deploy, forced restart). The whole batch of
  up to 500 customers was marked as done before any of them was processed, so when the queue
  retried the batch, every customer the crashed run never reached was silently skipped. Customers
  are now marked in small groups of 50 just before they are processed, so a crash can affect at
  most one such group.
