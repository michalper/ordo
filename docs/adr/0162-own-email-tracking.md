# ADR 0162: The store can count email opens and clicks itself

## Status

Accepted.

## Context

Opens and clicks feed the campaign funnel, split tests, the "message engaged" condition, best send
time and the SMS sent when a cart email is not opened. They came only from SendGrid's event reports, so
a store that sends its email any other way always saw zero and could not use these features.

## Decision

- With "Count Opens and Clicks Without SendGrid" on, the HTML of an email that Ordo logs is changed
  just before the message is built: links lead through `/ordo/email/click`, and a 1x1 image is loaded
  from `/ordo/email/open`. Both save the same events as SendGrid's reports do, so nothing that reads
  them changes.
- **Off by default.** It follows what a person does with an email, so the merchant decides and tells
  their customers.
- **Never together with SendGrid.** With a SendGrid key set for the store view, the emails stay
  unchanged. Otherwise each event would arrive twice.
- The target of a link is signed with the installation's own key. A wrong signature leads to the home
  page, so the address can't be used to send people elsewhere.
- One open per email and one click per link are saved, however often the address is loaded. The
  addresses are public and must not let anyone fill the table.
- The unsubscribe link is never changed.

## Alternatives considered

- **A table of short links**: nicer addresses, but one more table that grows with every email sent.
- **Checking the setting again on a click**: the click page runs in whichever store view the address
  falls into, which can have a different setting than the one the email was sent for. An email sent
  while tracking was on therefore keeps counting.

## Consequences

- Opens are an estimate: some mail programs load every image, others none. Mail scanners may open links.
- Links in emails sent before the installation's encryption key is changed lead to the home page. The
  unsubscribe links have the same limit.
- A repeated open does not add to the hours that best send time is based on.
