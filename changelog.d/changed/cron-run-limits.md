- Campaign sends to large audiences (segment sends, inactive customers, anniversaries), the retry
  of failed sends and the resume of delayed campaign steps now stop after about 4 minutes per run
  and continue on the next run, instead of one run going on for hours on a large store. Sends to
  inactive customers and anniversaries now run hourly through the day (first run at the same time
  as before) so that a large audience is finished the same day. When a provider keeps failing
  (for example SMS is down), retries to it pause for the rest of the run after 10 failures in a
  row, while retries to other channels go on.
