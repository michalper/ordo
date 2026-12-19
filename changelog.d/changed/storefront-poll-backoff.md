- The storefront check for new popups, notifications and surveys now slows down while there is
  nothing to show: each empty answer doubles the wait, up to 8 times the configured interval
  (2 minutes at the default 15 seconds), and it goes back to the configured interval as soon as
  something arrives or the visitor opens another page. Far fewer server requests from idle tabs.
