# ADR 0159: Joining the newsletter allows promotional emails

## Status

Accepted. Closes the follow-up left open by ADR 0027.

## Context

Promotional emails need an explicit opt-in (ADR 0027), but a store had no everyday way to collect
one: only the preference page of a logged-in customer or an admin, one customer at a time. On a new
install win-back, abandoned cart and campaign emails therefore reached almost nobody, while the
store's customers were agreeing to marketing email through Magento's newsletter sign-up all along.

## Decision

- Saving a newsletter subscriber of a customer as "subscribed" records the promotional email
  consent, "unsubscribed" takes it back (source `newsletter`). Waiting for confirmation records
  nothing: with double opt-in the consent starts when the link is clicked.
- The latest decision wins, except for two cases. An email opt-out for the whole channel (the
  unsubscribe link, a bounce, an admin) still blocks everything. And a guest's old sign-up that is
  linked to a new account does not replace a choice the customer has already made.
- A setting per store view, on by default. It affects only sign-ups made after the upgrade.
- Customers who joined earlier are included only when an admin asks for it with a button on the
  GDPR / Consent page. It runs in the queue (ADR 0115) and skips everyone with a choice of their own.
  Only the store owner knows whether the old sign-up text covered offers, so an upgrade must not
  decide that.

## Alternatives considered

- **Read the newsletter table while sending**, instead of storing a consent: no backfill, but two
  sources of truth, no entry in the consent log, and one more join in every batch check.
- **Include existing subscribers during the upgrade**: would start sending to thousands of people
  without anyone deciding it.

## Consequences

- Leaving Magento's newsletter now also stops Ordo's promotional emails. The other direction is
  unchanged: an unsubscribe link in an Ordo email does not remove the newsletter subscription.
- A guest subscriber without an account has no consent record, as before.
- Consent is per customer, not per website: with accounts shared between websites the last change
  counts for all of them.
