# ADR 0132: CLV recompute reads all customers in one grouped pass

## Status

Accepted. Deviates from the paged scan `RfmCalculator::SCAN_PAGE_SIZE` describes.

## Context

`ClvCalculator::computeClvForAllCustomers()` grouped non-canceled orders by customer in pages of
5,000 customers with LIMIT/OFFSET. MySQL cannot stop a GROUP BY early here: every page was a full
scan and grouping of `sales_order` (type ALL in EXPLAIN), 8-14 s per page on the large-store seed
(500k orders, ~30k buyers). The nightly recompute took ~38 s.

## Decision

One grouped query without LIMIT, rows fetched one at a time from the statement. Same columns and
filters; the result map is unchanged.

Measured on the same seed: ~6.9 s instead of ~38.8 s, peak memory 62 MB instead of 66 MB, identical
customers and scores (differences only from the clock moving between runs).

## Alternatives considered

- **Keyset paging** (`customer_id > last`, as RfmCalculator does). About as fast as one pass:
  ~6.9 s for the whole scan on the same seed, also with customer ids shuffled, because MySQL walks
  the customer_id index in order and stops each page after 5,000 customers. Not chosen only
  because one query is simpler; it is not the slow part. (An earlier per-page figure of ~6.5 s
  was the first, heaviest page, not every page.)
- **Fixed customer_id ranges through the customer_id index.** Index lookups for each order row
  were slower than the full scan (~11 s for one range of ~45k orders).

## Consequences

- The query result is buffered by the client library as before; the in-memory score map, which
  holds every buyer anyway, stays the largest part.
- `RfmCalculator` keeps its keyset paging: measured, it costs the same as one pass.
