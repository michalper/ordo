# 0158: Erasing a customer's data keeps what they opted out of

## Status

Accepted

## Context

A customer without a consent row for a channel may be messaged on it. Erasing a customer's data deleted
their consent rows too, so somebody who had unsubscribed and then asked for erasure was signed up again:
account emails came back, and their email address went to the ad platforms with the next audience sync. The
customer account itself stays, because erasing it is Magento's job and not this module's.

## Decision

Erasure deletes given consents and keeps refusals: rows with `consented = 0` in `ordo_customer_consent` and
`ordo_customer_consent_topic`. Such a row holds the customer id, the channel, when and where it was refused,
and nothing else.

The consent history is still deleted. The kept row already says when and where the customer opted out.

## Consequences

- The export for a customer after erasure still lists the refusals.
- Refusals erased before this version can't be brought back.

## Rejected

- **No row means no consent, for everybody.** It would stop messages to every customer who never touched
  their preferences.
- **Writing a refusal for every channel on erasure.** Asking for erasure is not the same as unsubscribing,
  and order-related reminders may still be wanted.
