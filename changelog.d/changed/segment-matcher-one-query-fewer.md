- Checking whether a customer is in a segment (`in_segment`/`not_in_segment`) runs one query
  fewer: `SegmentMatcher` no longer runs a `COUNT` before loading the same condition rows. Measured
  on a dev install: 100 checks of a one-condition segment went from 400 to 300 queries.
