- The scheduled reorder cycle recalculation and product feed refresh no longer run at the same
  time as the same work started with "Recalculate Now" / "Refresh Now" in the admin. Whichever
  starts second waits for the next turn instead of doing the whole heavy job twice at once.
