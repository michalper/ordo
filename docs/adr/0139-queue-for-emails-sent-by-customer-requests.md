# ADR 0139: Emails caused by a customer's request go through their own queue

## Status

Accepted.

## Context

The welcome email was rendered and sent inside the registration request. The customer waited for
the template (over half a second on the test store) and for the mail server, up to its timeout when
the server is down.

## Decision

- `QueuedEmailPublisher` puts the template, its values, the recipient and the store id on
  `ordo.automation.email`; `QueuedEmailConsumer` sends it through the same `ReminderEmailSender`,
  with up to three attempts.
- The message carries the finished values, not an entity id. With RabbitMQ a message published
  inside a database transaction can be read before that transaction commits, and an email that
  cannot find its customer or order would be lost.
- Its own queue, not the campaign one: a running campaign must not delay it.

Rejected: a pending-emails table with a cron. It needs a claim, a retry and a prune that the queue
already has.

## Consequences

- The email leaves up to about a minute later (Magento's cron starts the consumer).
- A store that lists its consumers by hand has to add `ordo.automation.email`, otherwise these
  emails are not sent. The admin warning about waiting Ordo queue messages covers that case.
- The recipient's name and address stay in the queue table until Magento cleans up old messages.
