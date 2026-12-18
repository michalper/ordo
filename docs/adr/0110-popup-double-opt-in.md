# ADR 0110: Double opt-in for the newsletter signup popup

## Status

Accepted.

## Context

The signup popup (ADR 0043) subscribes the typed address straight away. Many stores need a
confirmation link first (double opt-in): the address joins mailings only after its owner
clicks it, so nobody can sign up someone else's address.

Magento's own newsletter already does this. With Customers → Newsletter → Subscription
Options → Need to Confirm set to Yes, `Subscriber::subscribe()` stores the address as
unconfirmed and emails a confirmation link, and the address is mailed only after the click. The
popup calls that same method, so double opt-in already worked. What didn't: the popup closed
without a word, so visitors had no reason to look for the confirmation email.

## Decision

- **Use Magento's confirmation, add none of our own.** When the address is unconfirmed after
  subscribing, the endpoint answers `confirm: true` and the popup shows "check your inbox and
  click the link" (translated, from the page) instead of closing. Without the setting nothing
  changes.
- **Point to the setting** from the popup's own setting in Ordo's admin, since a store owner looks
  there, not in Magento's newsletter options.

## Alternatives considered

- **An Ordo-specific confirmation flow** (own signed link, own pending table, own email).
  Rejected: it duplicates what Magento ships, would disagree with the newsletter's own
  "Need to Confirm" setting, and would leave two subscription states to keep in step.

## Consequences

- The `newsletter_signup` visitor tag is still added on submit, before confirmation. It only
  drives on-site campaigns for that visitor's own browser; it never emails the typed address.
