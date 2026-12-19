- Churn risk (the nightly churn-risk tagging and the `churn_risk_at_least` segment/campaign
  condition) now reads order history one page of customers at a time instead of loading every
  order of the store into memory at once - same results, far lower memory use on large stores.
