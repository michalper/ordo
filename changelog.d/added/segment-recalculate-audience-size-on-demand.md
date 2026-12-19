- Segment audience size can be recalculated on demand without waiting for the hourly refresh: the
  "Refresh" button on the segment edit page and the new "Recalculate Audience Size" action in the
  segment list queue the recount and return immediately. It runs in the background one segment at
  a time, the edit page shows "Recalculating..." until the new count is saved, and the list marks
  segments that are being recalculated. Repeated requests for the same segment are merged, and a
  segment counted in the last 5 minutes is not counted again. Needs the
  `ordo.automation.segment.audience_size` queue consumer (started by Magento's cron consumer
  runner by default).
