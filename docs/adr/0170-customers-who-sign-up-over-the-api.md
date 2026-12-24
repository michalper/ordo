# ADR 0170: Customers who sign up over the API count as new, imported ones do not

## Status

Accepted.

## Context

The welcome email, the "Customer Registered" campaigns and lead routing start from the event of Magento's
own sign-up page. In a shop with a separate storefront customers sign up over GraphQL or REST, that event
never comes, and none of the three worked.

The same API calls are used by other systems, such as an ERP, to copy customers into the shop.

## Decision

- An account created over GraphQL or REST **without a token** is a customer signing up. It gets the
  welcome email, the campaigns and a sales rep, as on Magento's own page.
- An account created with an admin's or an integration's token, or in the admin, gets none of them, as
  before.
- Ordo announces it with an event of its own, not with Magento's, which other extensions listen to and
  do not expect here.

## Alternatives considered

- **Every new account, however created**: the first synchronisation with an ERP would send a welcome email
  to the whole customer base.
- **Sending Magento's own event**: other extensions would start doing things a shop never saw them do.

## Consequences

- A shop whose storefront signs customers up through its own server with an integration token still gets
  no welcome email. Nothing in the call tells it apart from a synchronisation.
- A shop that already sends Magento's event for these sign-ups itself gets the welcome email twice until
  it removes that code.
- Referral codes still work on Magento's own storefront only, because the code is kept in its session.
