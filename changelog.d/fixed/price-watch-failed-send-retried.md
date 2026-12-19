- Price-drop and back-in-stock alerts are retried after a failed send. If sending the alert
  failed (for example the mail server was briefly unreachable), the watch already remembered the
  new price or stock status, so the next scan saw nothing new and the alert was never sent. A
  failed send now puts the watch back exactly as it was, and the next scan sends it again.
