# ADR 0163: On-site tracking can wait for cookie consent

## Status

Accepted.

## Context

The tracker set its visitor cookie and recorded what a visitor does from the first page view, whatever
the visitor answered in the store's cookie notice. Many stores may not do that before a yes.

## Decision

- A setting makes tracking wait: for Magento's own cookie notice, or for another cookie tool.
- Every such tool keeps the visitor's answer in a cookie. The merchant enters its name and the text
  that means yes; for Magento's notice both are known. No tool is supported by name.
- The browser decides, because pages are cached and look the same for everyone. Before a yes nothing is
  stored, sent or started: no visitor cookie, events, popups, newsletter popup, or `dataLayer` entries.
  A visitor cookie from earlier is removed.
- The cookie is checked once a second until the yes, so tracking starts without a reload. Events of
  the current page are kept in memory until then and sent after the yes.
- What the server records by itself for logged-in customers (cart and wishlist additions) follows the
  same answer.
- **Off by default**, so an update changes nothing in a running store.
- If the setting is on and the answer can't be read (Magento's notice is switched off, no cookie name
  entered), nothing is tracked.

## Alternatives considered

- **A JavaScript function for the cookie tool to call**: needs work in every theme, and each tool calls
  it differently.
- **Tracking without a cookie before the yes**: still records a person's behaviour without consent.

## Consequences

- With the setting on, guests who have not accepted can't turn on push messages or product alerts,
  which are tied to the visitor cookie. Logged-in customers can.
- A headless store sends events through GraphQL without cookies and has to ask for consent itself.
- Orders and carts, which Magento stores anyway, are used as before.
