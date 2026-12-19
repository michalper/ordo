# ADR 0108: Read-only REST for segments and the message log

> Update: `/segments/:id/customers` is now paged and served from stored membership - see ADR 0117.

## Status

Accepted.

## Context

REST covered campaigns, offers, tags and reorder cycles, but not segments or the message log.
An ERP, BI tool or CRM had no way to ask "who is in segment X", "which segments is this customer
in" or "what did we send this customer" without an admin session.

## Decision

- **Read-only.** `GET` routes only: segment list and by id, a segment's members, a customer's
  segments, and the message log with `searchCriteria`. Writing a segment means writing its
  conditions, including nested groups (ADR 0095). The admin form and its save processor already
  do that, and a second write path would have to repeat their validation. The message log is
  written by the senders. Writes can be added later if someone needs them.
- **Membership is computed live**, through the same `SegmentMemberResolver` and `SegmentMatcher`
  the campaign engine uses, so REST answers exactly as an `in_segment` condition would. There
  is no membership table to go stale.
- **A disabled segment has no members**, in both directions, the same as in campaigns (#635).
- **ACL per area**: `Ordo_Automation::segments` and `Ordo_Automation::message_log`, the same
  resources as the admin grids, so an integration's role gets exactly what an admin role
  would see.

## Consequences

- `/segments/:id/customers` on a large segment computes and returns every member in one
  response, the same as `/tags/:tag/customers`.
- `/customers/:id/segments` checks every enabled segment, one match each.
