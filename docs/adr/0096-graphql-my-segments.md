# ADR 0096: `ordoMySegments` GraphQL query

## Status

Accepted.

## Context

ROADMAP.md's "GraphQL storefront API" effort has shipped tracking (Phase 1) and My Offers/credit
limit (Phase 2) - the next natural gap is letting a headless/PWA storefront personalize content by
which Ordo segment(s) the current customer belongs to, the way `ordoOffers`/`ordoCreditLimit`
already expose offer/credit-limit state.

Checked before designing this: there's no existing "given a customer, which segments do they
match" method anywhere. `Model/Segment/SegmentMemberResolver::getMatchingCustomerIds()` and
`Model/Segment/SegmentMatcher::isCustomerInSegment()` both go the other direction or operate one
segment at a time. The closest precedent is
`Model/Customer360/Customer360SnapshotBuilder::getMatchingSegmentNames()`, which already loops
every `enabled` segment and calls `SegmentMatcher::isCustomerInSegment()` per segment for a single
customer's admin-facing Customer 360 page - live, uncached, accepted as "the right tradeoff for a
single-customer view" per that class's own docblock.

The real problem this ADR actually had to solve: `ordo_segment` has **no customer-facing copy at
all**. `name` is explicitly admin-facing (`etc/db_schema.xml`'s own column comment), and there is
no "customer-facing vs internal/operational" distinction - a storefront-exposed query that simply
loops every `enabled` segment would indiscriminately surface every admin-named segment, including
ones built purely for internal purposes (e.g. a `segment_blast` campaign trigger, or an `in_segment`
condition used elsewhere) that were never meant to be seen, let alone named, for a customer.

## Decision

- **New `customer_facing` boolean column on `ordo_segment`** (`etc/db_schema.xml` +
  `etc/db_schema_whitelist.json`), default `0` (opt-in). A new checkbox field on the segment admin
  form (`ordo_segment_form.xml`), next to "Enabled", with a tooltip explaining what it does. This
  is a second, independent toggle from `enabled` - a segment can be enabled (actively matching
  customers, usable by `in_segment`/`segment_blast`) without ever being exposed to the storefront.
- **`ordoMySegments: [OrdoSegment]`** (`entity_id`, `name`) added to `etc/schema.graphqls`, new
  resolver `Model\GraphQl\Resolver\MySegments`. Guest → empty array (`CustomerIdResolver::
  resolveCustomerId()`, not `requireCustomerId()`) - "which segments am I in" is naturally empty
  for a guest, not an authorization error, matching `ordoOffers`'s own convention rather than
  `ordoCreditLimit`'s hard-error one.
- **Resolver logic is its own loop**, not a new shared method on `SegmentMatcher` or a refactor of
  `Customer360SnapshotBuilder`'s existing one: filters the segment collection to
  `enabled = 1 AND customer_facing = 1`, then calls `SegmentMatcher::isCustomerInSegment()` per
  segment, same shape `Customer360SnapshotBuilder` already uses for its own (different) purpose.
  Two independent "loop + isCustomerInSegment()" call sites already existed in spirit
  (`Customer360SnapshotBuilder`, `Block\Adminhtml\Rfm\Grid\Column\MatchingSegments`) before this
  change; this is a third, with its own additional `customer_facing` filter the other two must
  never apply (an admin's Customer 360 view should still see every matching segment regardless of
  whether it's customer-facing). Not extracted into a shared method, to avoid coupling
  `SegmentMatcher` - a pure matching engine - to a GraphQL-shaped return type, and to avoid
  touching `Customer360SnapshotBuilder`'s own existing, working test suite for a refactor this
  feature doesn't require.
- **No caching.** `Customer360SnapshotBuilder`'s own docblock already establishes live-compute as
  the accepted cost for a single-customer membership check; `ordoMySegments` is the same shape
  (one customer per request, nothing to batch/amortize the way the RFM grid column's per-page
  cache does across many customers). Revisit only if this specific query shows up as a real
  performance problem - there's no existing per-customer membership cache to reuse today.

## Consequences

- Every segment that existed before this change defaults to `customer_facing = 0` - nothing
  becomes newly exposed to the storefront on upgrade. An admin must explicitly opt each segment in.
- `ordoMySegments` cost scales with the number of `customer_facing` segments, not all enabled
  segments - expected to stay small in practice, since this is deliberately an opt-in subset.
- GraphQL only ever sees `entity_id`/`name` for a segment - no conditions, no `condition_logic`,
  nothing else from `ordo_segment` is exposed.
