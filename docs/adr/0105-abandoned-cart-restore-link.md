# ADR 0105: A signed link that brings an abandoned cart back

## Status

Accepted.

## Context

The abandoned cart email's button linked to the store's plain cart page. That only shows the
cart in the browser session that built it. A guest who opens the email on their phone, or in a
different browser, sees an empty cart, which is the common case for an email.

## Decision

- **A signed, stateless link** (`ordo/cart/restore?token=<quoteId>.<expiresAt>.<signature>`), the
  same shape as the one-click unsubscribe token (ADR 0058). The signature uses the installation's
  own crypt key, so there's nothing to store and nothing to configure, and nobody can point the
  link at another cart or extend it. It's valid for 30 days. A stored random token per reminder
  was the alternative; it would need a table and cleanup for no extra safety here.
- **Guest carts** are put back into the browser that opens the link.
- **A customer account's cart is never opened by the link alone.** The visitor is sent to sign
  in, and Magento loads the account's cart after sign-in by itself. The email can be forwarded
  or read by someone else; signing in is what proves they may use the account.
- **A visitor who is already signed in keeps their own cart.** A guest link never replaces it.
- An invalid, expired, ordered or emptied cart opens the normal cart page with a short note.

## Consequences

- Anyone holding a guest's email can open that guest's cart for 30 days. That's the same exposure
  as the email itself, which already lists the cart's items.
- Changing the crypt key invalidates every link already sent (they then open the cart page).
