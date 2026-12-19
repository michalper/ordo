- Order approval reminders now escalate when order approval is switched on for only some store
  views. Held orders were already stopped per store view, but the reminder job only looked at
  the default store view's settings, so if approval was off there, stale approvals in the other
  stores were never escalated. Escalation timing, reminder cap and escalation chain are now also
  read from each order's own store view.
