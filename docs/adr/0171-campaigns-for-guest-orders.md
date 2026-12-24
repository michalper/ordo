# ADR 0171: Order campaigns can run for guests

## Status

Accepted.

## Context

Order campaigns (placed, shipped, canceled, refunded) skipped every order placed without an account.
In many shops that is a large part of all orders.

## Decision

- A store setting, **off by default**, lets guest orders start these campaigns. Campaigns a shop already
  has were written for customers, so an upgrade alone must not start emailing other people.
- The context of a guest campaign names the order, never the email address. Queues, waiting steps, retries
  and failed messages hold no copy of the address; the email action reads it from the order when it sends.
- Magento's newsletter list is the guest's consent: marketing only for a subscribed address, account
  updates unless the address unsubscribed. Unsubscribing from the email marks the address there, and adds
  it as unsubscribed when it wasn't on the list.
- The unsubscribe link holds a signed order number, so no address appears in a URL.
- When the guest's address belongs to an account on that website, the email follows that account: its
  consent, limits and unsubscribe link. Otherwise checking out without logging in would get around a
  customer's own choice.
- The message limit counts a guest's messages by address. Quiet hours use the store's time zone.

## Alternatives considered

- **A setting in each campaign**: more precise, but every existing campaign would need a decision and a new
  column. A condition can tell guests and customers apart instead.
- **Our own list of guests who unsubscribed**: a second place to look when Magento already has one that
  shops export and clean.
- **Treating the order as the account's order when the address matches**: anyone can type any address at
  checkout, so tags and points must not follow it. Only the email does.

## Consequences

- Only the email action reaches a guest. Actions that need an account do nothing, and conditions about a
  customer are not met.
- A guest is never held out for measuring a campaign's effect, and their sends are not counted in campaign
  conversions, which are kept per customer.
