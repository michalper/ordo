# 0155: Count unsaved segment conditions in the queue

## Status

Accepted

## Context

An admin who builds a segment wants to know how many customers it holds before saving it. Resolving a
segment reads the whole customer base: seconds to minutes on a big store. Until now only a saved segment
could be counted, and a segment that was just saved had no number until somebody asked or the hourly cron
ran.

## Decision

"Count customers" on a changed or new segment sends what is on the form. `Model/Segment/SegmentCountPreview`
stores it and publishes a message to the queue that already recounts saved segments; the page polls for the
result. One consumer does all the counting, so any number of impatient admins costs one count at a time.

The conditions are kept in `ordo_segment_count_preview`, one row per admin user. A new request replaces the
row and gets a new token; the message of a replaced request finds no row and does nothing. So clicking ten
times counts once or twice, and the table never needs a prune.

Saving a segment queues its count. Because of that, the cron and segment blasts now take over a segment
that waits in the queue (they used to skip it): on a store where no consumer runs they would otherwise
find every segment just saved "busy".

"Show customers" is Magento's own customer grid with a filter by the stored members
(`ordo_segment_member`), so opening it resolves nothing. Conditions that aren't saved have no stored
members and offer no list.

## Rejected

- Counting in the request with a time limit: the big stores that need the number most would get none.
- Saving a hidden draft segment to count: it would show up in lists, exports, REST and the cron.
- Putting the conditions in the message: a replaced request would still be counted.
- A list page of our own: it would repeat the columns, filters, export and mass actions of the customer
  grid.
