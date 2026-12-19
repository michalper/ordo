- Recurring-schedule campaigns now run at the time the admin typed, in the store's own timezone -
  "every Monday at 08:00" used to be read as 08:00 UTC, so a store in Warsaw got it at 09:00 or
  10:00 local time (and a schedule near midnight could land on the wrong day). The field is now
  labeled "store timezone", like the one-off scheduled date, and its hint no longer claims that a
  minute off the 5-minute grid never runs.
