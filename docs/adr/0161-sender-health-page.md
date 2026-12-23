# ADR 0161: Sender Health page, checked in the queue

## Status

Accepted.

## Context

A store can set up every campaign well and still reach nobody, because its emails land in spam. The
usual cause is a missing SPF or DMARC record of the sender's domain, or many emails to addresses that
do not exist. Nothing in the admin showed this.

## Decision

- One page checks the domain of every active store view's sender address for SPF and DMARC, and shows
  the share of emails that came back in the last 30 days.
- The check runs as a background job (ADR 0115) when an admin asks for it. A domain lookup can hang
  for many seconds and counting messages grows with the log, so neither runs in a request. The result
  is one entry in Magento's `flag` table; opening the page reads only that.
- A failed lookup is shown as "Could not check", never as "Missing".
- DKIM is not checked. Its record has a name chosen by the mail provider which Ordo cannot know, so the
  page says where to look instead.

## Alternatives considered

- **Ask an outside service for a full report**: covers DKIM and blocklists, but sends the store's
  domain to a third party and needs an account.
- **A nightly check with a warning in the admin**: these records rarely change. It can be added on top
  of the same report if stores ask for it.

## Consequences

- The share of returned emails needs delivery reports, which today come only from SendGrid. Without
  them the page says that it is not known.
- The queue consumer's server must be able to look up public domain names.
