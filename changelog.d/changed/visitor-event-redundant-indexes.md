- The storefront visitor event table drops two indexes that duplicated existing ones (the
  customer and visitor lookups are served by the customer + date and visitor + date indexes).
  Less disk space and less work on every tracked event; no query got slower.
