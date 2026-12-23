# ADR 0160: Stop emails to an address that does not exist

## Status

Accepted.

## Context

When the mail provider reported a bounce, only the message's own log row changed. The next campaign
or reminder wrote to the same dead address again. Mailbox providers read repeated mail to addresses
that do not exist as a sign of spam, which hurts delivery to everyone else.

## Decision

- A permanent bounce (SendGrid event `bounce` of type `bounce`) records an email opt-out with its own
  source, `email_bounced`. A temporary refusal (type `blocked`) changes nothing.
- Nothing happens when the customer's address has changed since the message was sent, or when the
  customer has already opted out: the original opt-out and its source stay.
- When the customer's address changes, an opt-out with this source, and only this one, is lifted.
- The GDPR / Consent page says why emails to this customer stopped.

## Alternatives considered

- **A separate list of blocked addresses**: does not mix a dead address with a customer's decision,
  but every sender and every batch check would need a second lookup. The source already tells the
  two apart where it matters.
- **Stop after several bounces**: needs a counter for no gain, the provider already separates
  permanent bounces from temporary ones.

## Consequences

- Works only for stores that send through SendGrid and set up its event webhook. Plain SMTP reports
  no bounces to Magento.
- Order confirmations and other mail sent by Magento itself are not affected.
- Bounces reported before the upgrade are not applied; the address is stopped at its next bounce.
