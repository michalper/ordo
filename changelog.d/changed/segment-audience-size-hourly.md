- The segment list's "Estimated Audience Size" column is now refreshed every hour instead of every
  15 minutes, cutting the background database load of re-counting every segment by four. The
  segment edit page's "Refresh" button still gives an up-to-the-moment count on demand. The
  audience-size history kept for each segment now gets a new entry only when the size actually
  changes, instead of one entry per segment every 15 minutes, so it no longer grows without limit.
