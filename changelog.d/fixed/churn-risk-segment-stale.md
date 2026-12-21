- Segments with a "churn risk" condition no longer keep customers who have since ordered again.
  The background workers that count segments and run bulk actions and segment campaigns kept the
  churn risk figures from their first use until they were restarted; they now refresh them on every
  segment count, the same as the other customer score conditions.
