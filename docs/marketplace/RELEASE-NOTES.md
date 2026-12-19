# Ordo — Marketplace Release Notes

Adobe Commerce Marketplace asks for release notes as plain text per submitted version — merchant-facing
("what this version gives you"), not `docs/CHANGELOG.md`'s internal, PR-by-PR engineering log. Copy the
relevant entry below as-is into the submission form's release notes field; add a new entry above it for
every future version submitted to the Marketplace (newest first), written in the same plain style.

---

## 1.20.0

This release brings the Marketplace listing up to 1.20.0. It includes everything from 1.10 to 1.19.1 (condition groups with AND/OR logic, checkout and wishlist abandonment, holdout groups, Google Wallet loyalty card, preference center, RCS and two-way SMS/WhatsApp, and more), plus:

New in 1.20.0:

- "My Points" page in the customer account: points balance and history, one-click exchange of points for a coupon, and the customer's referral link
- Time-limited campaign coupons, with a "Coupon Expiring Soon" reminder before an unused coupon runs out
- Discounts for a segment: "Customer is in Ordo segment" condition in Magento's own cart price rules
- Weekly summary email for the store owner: messages sent, orders and revenue that followed, best and weakest campaign, alerts
- Admin warning when Ordo's scheduled jobs or queue stop, since then nothing is sent
- Send test mode for staging copies: all emails go to one test address, other channels are only logged
- Double opt-in for the newsletter signup popup (with Magento's "Need to Confirm" option on)
- The abandoned cart email's "Return to cart" button works on any device
- Read-only REST API for segments, segment members and the message log; GraphQL for the referral code and Google Wallet card
- Reminder scans skip carts, wishlist items and orders older than 30 days by default, so switching a feature on doesn't contact customers about months-old activity

Fixes and improvements:

- Abandoned cart reminders, frequency cap and SMS/RCS/WhatsApp sender follow each store view's own settings
- A disabled segment matches nobody, in campaigns and in cart price rules alike
- Saving a campaign keeps its A/B split and condition groups; export/import keeps holdout and exit conditions
- Reorder reminders work for products with variants, are sent once per expected date, and link to the product
- One-off scheduled campaigns go out at the entered time in the store's own timezone
- Tighter access checks for admin roles and for REST/GraphQL customer features

---

## 1.19.1

This release catches the Marketplace listing up from 1.9.0 to 1.19.1, bringing everything added since:

New capabilities:

- Customer group, country, cart value and refund amount conditions, so a campaign or segment can
  target exactly the customers it should
- Condition groups with AND/OR logic, nested as deep as needed, in both campaigns and segments
- "Checkout abandoned" trigger, a stronger signal than an abandoned cart, plus "segment blast" for a
  one-time or scheduled send to a whole segment, and "search with no results"
- Wishlist abandonment and stalled payment reminders
- Campaign holdout group, to measure how many extra sales a campaign really brings
- Exit conditions: a multi-step campaign stops as soon as the customer has, for example, placed an order
- Split tests can now pick the winner by revenue, not just by clicks
- Google Wallet loyalty card with the customer's points and tier
- "Spin the wheel" reward popup, and on-site survey questions (text or multiple choice)
- Double-sided referral rewards, with a warning on likely self-referrals
- Loyalty milestones (1st, 5th, 10th order...) and churn-risk scoring, shown on the Customer 360 page
  and in the sales rep digest
- Storefront preference center: customers choose their channels, topics and how often they hear from
  the store; every email gets a one-click unsubscribe link
- RCS as a messaging channel, two-way replies to SMS and WhatsApp, and WhatsApp read receipts
- Thank-you page cross-sell widget and acquisition source (UTM) capture
- GraphQL access to the customer's segments, for headless storefronts

Fixes and improvements:

- Follow-up reminders (abandoned cart, checkout, browse, wishlist) are spaced out by the configured
  delay instead of going out at every cron run
- Recurring schedules fire reliably, and website-limited campaigns no longer reach customers of other
  websites
- Per-store-view settings (email and push channels, quiet hours, GA4/Meta/webhook actions) are respected
- Anniversary campaigns no longer fire on the day of registration, and handle 29 February
- Flow editor: actions keep their canvas order, and undo/redo keeps what was typed
- Release packages are now signed, and the project holds the OpenSSF Best Practices Silver badge

---

## 1.9.0

This release catches the Marketplace listing up from 1.2.0 to the current 1.9.0, bringing everything
added since the initial release:

New capabilities:

- Loyalty points — customers earn and redeem an ongoing points balance for coupons, separate from the
  existing tier-based loyalty program
- Newsletter signup popup for anonymous visitors, tied into real Magento newsletter subscriptions
- "Only N left in stock" and "N people viewed this today" storefront widgets, drop-in for any theme
- Server-side conversion reporting straight to GA4 and Meta Conversions API, bypassing ad blockers and
  browser privacy settings that often stop the on-page tracking tag from firing
- TikTok ad-audience sync, alongside the existing Google Ads and Meta integrations
- Birthday / registration-anniversary campaign trigger
- GTM dataLayer bridge and an exit-intent campaign trigger
- A full GraphQL storefront API (tracking, popups/notifications/surveys, My Offers, credit limit,
  price-watch and push subscriptions), for headless/PWA Studio storefronts
- Curated campaign template library (Welcome Series, Cart Abandonment Follow-up, VIP Upsell) to start
  from instead of a blank canvas
- Email template drafts, so an admin can edit a template's subject/content and publish only when ready
- Five new analytics reports: revenue/channel attribution, campaign comparison, cohort retention,
  purchase-funnel drop-off, and product performance, plus automated anomaly alerts on revenue/conversion
- Per-topic consent (Promotional vs. Account & Order Updates), so a customer who opts out of promotions
  still gets their credit-limit or order-approval alerts
- Full multi-website support — campaigns, segments, and score rules can each be scoped to specific
  websites on a multi-website install
- Czech (cs_CZ) added as a supported storefront locale

Also hardened several security and data-integrity issues found along the way (webhook signature
verification, ownership checks on subscription endpoints, an SSRF gap in the RSS content-block fetcher,
and transactional saves for campaigns/segments), and closed a large translation gap across the admin
configuration screens.

## Initial release

Ordo is marketing automation built directly into Magento Open Source — no Adobe Commerce B2B license,
no per-contact subscription. It runs a trigger/conditions/actions campaign engine against data Magento
already has, plus a small first-party tracking model, covering both B2C lifecycle automation and B2B
triggers most external marketing-automation tools can't see at all.

B2B features:

- Reorder reminders based on a customer's own purchase history
- Offer/quote expiry reminders
- Credit limit alerts, with an optional hard checkout block at 100% utilization
- Order approval workflow for orders above a per-customer spend limit
- Free gifts above a cart threshold, with cascading tiers

B2C features:

- Abandoned cart recovery
- Welcome email on registration
- Win-back / re-engagement emails
- SMS recovery via Twilio
- WhatsApp messaging via the Meta Cloud API
- Web Push notifications
- Price-drop and back-in-stock alerts

Shared foundation:

- Visual drag-and-drop campaign builder (trigger, conditions, actions)
- Customer segments, RFM and lead scoring
- Customer 360 view
- Referral program
- Email template version history
- On-site behavior tracking

Every feature has its own configuration toggle under Stores > Configuration > Ordo Automation and runs
on its own schedule, so merchants only turn on what they need.

Full documentation: <https://github.com/michalper/ordo/wiki>
Support: <https://github.com/michalper/ordo/issues>
