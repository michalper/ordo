# ADR 0103: Send test mode

## Status

Accepted.

## Context

A staging or test copy of a live store has the live store's customers. With Ordo's crons and
queue consumers running, that copy sends real emails, SMS, WhatsApp and push messages to them.
Ordo needed a switch that guarantees no message from such a copy reaches a real customer.

## Decision

- **One installation-wide switch** (`ordo_channels/test_mode/*`, default scope only). A staging
  copy is one whole installation. A per-store-view switch could be left off for one store view
  and still contact that view's customers.
- **Email is redirected to one test address, so QA can still read it.** With no test address
  set, it isn't sent at all. The redirect sits in the two places that build an Ordo email
  (`SendEmail` and `ReminderEmailSender`), not in a plugin on Magento's mail transport, so the
  store's own order and account emails are not affected.
- **Every other channel is stopped at the provider sender** (`AbstractTwilioMessageSender`,
  `WhatsAppSender`, `PushSender`), through one plugin. That's the last step before a message
  leaves the store, so no campaign action, cron or admin screen calling a sender can slip past.
  It's also the lowest point that knows which channel is being sent. The suppressed message gets
  a stand-in provider id (`test-mode-…`) and is logged like a real send, so the rest of the flow
  (message log, retries, statistics) behaves as it does in production.

## Consequences

- On a test copy, the message log shows these sends as "sent" with a `test-mode-` provider id.
- A new email send path has to go through `SendTestMode::emailRecipient()`. A new non-email
  provider sender has to be added to the plugin's `di.xml` list.
