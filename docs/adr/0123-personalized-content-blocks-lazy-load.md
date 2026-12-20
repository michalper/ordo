# ADR 0123: Personalized content blocks lazy-load the customer's variant on cached pages

## Status

Accepted.

## Context

An on-site content block (Block\Frontend\ContentBlock\Render) whose producer depends on the
customer - today only the recommendations producer - reads the customer session while the page
renders. On a full-page-cached page Magento depersonalizes the layout before blocks render, so
the session always reads as a guest: every customer saw the guest (best-sellers) variant, and
the "personalized" part never worked behind Varnish or the built-in page cache. Making the page
uncacheable to fix it would cost every visitor a full page render.

## Decision

- **The page stays cached with the guest variant inside a placeholder.** A producer that depends
  on the customer implements `PersonalizedProducerInterface`. For such a block Render wraps the
  guest output in a placeholder carrying the block identifier and the endpoint URL, plus one
  deferred script tag (`content-block-personalize.js`). Guests see exactly what is cached.
- **A small uncached endpoint returns the logged-in customer's variant.** `ordo/track/contentblock`
  answers `{logged_in, html}` for one enabled, personalized block: one lookup by identifier and
  one producer render for one customer (the single-customer recommendation queries plus up to
  the block's product count). Anything else answers `html: null` and the guest variant stays.
- **Guests make no extra request.** Magento's own login state is not readable from JavaScript on
  a cached page (session and X-Magento-Vary cookies are HttpOnly), so the module sets its own
  script-readable `ordo_logged_in=1` cookie on `customer_login` and deletes it on
  `customer_logout`. The script only fetches when that cookie is set. A session that expires
  without a logout leaves the cookie behind; the endpoint then answers `logged_in: false`, the
  script deletes the cookie, so a stale flag costs one request.
- **On pages that are not cached** the session is real during rendering, so a logged-in
  customer still gets their variant inline with no placeholder and no request, as before.
- The script is separate from tracker.js because tracker.js only loads when storefront
  tracking is enabled, and content blocks do not depend on tracking.

Rejected:

- Marking the block or page uncacheable: a full page render for every visitor of that page.
- Varnish ESI for the block: Magento's ESI blocks are cached per URL and TTL, not per customer,
  and the built-in page cache does not support ESI at all.
- Detecting login from Magento's private-content local storage (`mage-cache-storage`): depends
  on the theme's customer-data implementation; a cookie the module controls works on any theme.
