- Segment membership is now saved whenever a segment's audience size is counted (hourly, or when
  you click Refresh next to the audience size), and the screens that need it read the saved list
  instead of working it out again each time. On a large store the RFM grid's "Matching segments"
  column, the Segment Overlap page and the segment bulk actions now respond in about two seconds
  instead of seven to twenty. Their numbers are as of the segment's last count; the Overlap page
  says so. A brand new segment shows "not calculated yet" on the Overlap page until its first
  count, which starts automatically.
- Segment broadcast campaigns now check each segment for new members at most once an hour instead
  of re-working out the whole segment every five minutes. New members of a segment get the
  broadcast up to an hour later than before.
- Bulk actions on a segment now return straight away for any segment size; the members are worked
  out in the background at the moment the action runs.
- REST API: `GET /V1/ordo/segments/:id/customers` is now paged (`pageSize`, default 1000, up to
  5000; `currentPage`, default 1) and returns members as of the segment's last count. A segment
  that has never been counted answers with an error asking to retry, and its first count starts
  automatically. Integrations that read every member in one call need to page through the results.
