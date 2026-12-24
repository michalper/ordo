# ADR 0107: Time-limited Ordo coupons and an expiry reminder

## Status

Accepted.

## Context

A campaign's `generate_coupon` action minted coupons that worked for as long as their cart price
rule did. Stores wanted the usual "10% off, valid for 7 days" offer, plus a reminder before it runs
out. Magento stores an expiration date on each coupon (the "Manage Coupon Codes" grid shows it)
but never checks it: only the rule's own end date limits a coupon.

## Decision

- **`generate_coupon` gets an optional "Valid for (days)".** The coupon's expiry goes into a new
  `ordo_coupon_expiry` table (coupon, customer it was minted for, expiry, reminder claim), and into
  Magento's own `expiration_date` column so the coupon grid shows it.
- **Ordo enforces the expiry itself**, with an after-plugin on `Magento\SalesRule\Model\Utility::
  canProcessRule()`. That method exists in every Magento version Ordo supports, and refusing the
  rule there is enough: Magento then also refuses the code when it's typed into the cart. Only
  coupons in `ordo_coupon_expiry` are affected. Coupons Magento generates keep working exactly as
  before. Enforcing `expiration_date` for every coupon was the alternative, but Magento's own
  generator fills it with the rule's end date at midnight, so it would have cut the rule's last
  day short for coupons Ordo never touched.
- **A coupon valid no longer than the reminder period gets its reminder halfway**, not right after it was
  created (added later: a 2-day coupon with a 3-day reminder was "expiring soon" at once).
- **The reminder is a campaign trigger, `coupon_expiring`**, dispatched by a cron (hourly)
  `reminder_days_before` days ahead (default 3, 0 = off), once per unused coupon. The merchant
  writes the message as a campaign, the same as the loyalty points expiry reminder (ADR 0090).
  Context: `customer_id`, `coupon_code`, `coupon_expires_at`.
- **The expiry lookup remembers each code's date, not the yes/no answer.** A queue consumer keeps
  the same object for hours, and "still valid" has to turn into "expired" when the time passes.

## Consequences

- One extra query per coupon code per request when a coupon is in the cart.
- A coupon minted by a campaign with no customer in its context still expires; it just can't be
  reminded about.
- The `ordo_coupon_expiry` row is deleted with its coupon (and the coupon with its rule), and it's
  included in the customer's GDPR export and erase.
