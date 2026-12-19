- Segment blast, customer inactive and anniversary campaigns no longer re-check every customer
  one by one on every run - customers who already received the campaign are now skipped with
  one lookup per thousand customers, so a large segment blast that stays enabled no longer puts
  tens of thousands of database queries on every 5-minute run.
