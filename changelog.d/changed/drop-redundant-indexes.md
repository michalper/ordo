- Removed four database indexes that duplicated the start of another index (price watches by
  customer and by visitor, order approvals by status, referrals by referrer). Every lookup they
  served uses the longer index instead; saving a price watch, approval or referral now updates
  fewer indexes. A test now fails if such a duplicate index is added again.
