- Storefront tracking no longer sends a "page view" request to the server on every page. Nothing
  used those records, so each pageview now makes one request fewer and writes one row fewer. The
  page view still goes to Google Tag Manager's data layer when that bridge is on.
