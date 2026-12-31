# Ordo — Marketing Automation for Magento Open Source

![Ordo — Marketing Automation for Magento Open Source](.github/assets/hero.svg)

[![CI](https://github.com/michalper/ordo/actions/workflows/ci.yml/badge.svg)](https://github.com/michalper/ordo/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/michalper/ordo/graph/badge.svg?token=JYXG9P7692)](https://codecov.io/gh/michalper/ordo)
[![Quality Gate Status](https://sonarcloud.io/api/project_badges/measure?project=michalper_ordo&metric=alert_status)](https://sonarcloud.io/project/overview?id=michalper_ordo)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/michalper/ordo/badge)](https://scorecard.dev/viewer/?uri=github.com/michalper/ordo)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/17032/badge)](https://www.bestpractices.dev/projects/17032)
[![PHP](https://img.shields.io/badge/php-8.3%2B-777bb4)](composer.json)
[![Magento](https://img.shields.io/badge/magento-2.4.8%20%7C%202.4.9-orange)](composer.json)
[![Mage-OS](https://img.shields.io/badge/mage--os-4.2-orange)](#compatibility)
[![License: OSL-3.0](https://img.shields.io/badge/license-OSL--3.0-blue)](LICENSE)
[![Dependabot](https://img.shields.io/badge/dependabot-enabled-025E8C?logo=dependabot&logoColor=white)](.github/dependabot.yml)
[![Code Style](https://img.shields.io/badge/code%20style-Magento2%20Coding%20Standard-orange)](phpcs.xml.dist)
[![Open Issues](https://img.shields.io/github/issues/michalper/ordo)](https://github.com/michalper/ordo/issues)

*[Czytaj po polsku](README.pl.md)* · [ordo.marketing](https://ordo.marketing) ·
[Adobe Commerce Marketplace](https://commercemarketplace.adobe.com/michalper-ordo.html)

A full campaign automation engine (trigger → conditions → actions, drag-and-drop canvas) that runs *inside*
stock Magento Open Source — no Adobe Commerce B2B license, no per-contact MA subscription. Triggers are computed
from data Magento already has (orders, quotes, customers, carts), or from a small first-party data model added
alongside it.

Covers both classic B2C lifecycle automation (abandoned cart, win-back) and B2B triggers most external MA tools
can't see at all — credit limit alerts, order approval workflows, reorder reminders — because they never had
access to that data.

![Building a campaign on the Flow canvas — a Cart Abandoned trigger feeding an Order Total ≥ condition into a Send Email action](.github/assets/flow-canvas-demo.gif)

## Features

**B2B**

- Reorder reminders based on a customer's own purchase history.
- Offer/quote expiry reminders (`ordo_offer`).
- Credit limit alerts (cron + `GET /V1/ordo/credit-limit/mine`), with an optional hard checkout block at 100%
  utilization, for all or only chosen payment methods.
- Order approval workflow — orders above a per-customer spend limit are held for a token-based admin approve/reject
  email, with escalation for unresolved approvals.
- Free gift above a cart threshold — admin-defined gift pool with cascading cart-subtotal tiers, selected via REST.

**B2C**

- Abandoned cart recovery, capped per cart, plus a `checkout_abandoned` campaign trigger for the
  stronger, later-funnel signal of a shopper who reached checkout and dropped, distinct from one
  who only added to cart.
- Welcome email on registration.
- Win-back / re-engagement email after N days of inactivity, self-clearing once the customer orders again — either
  the built-in, single fixed-threshold cron, or a composable `customer_inactive` campaign trigger with its own
  per-trigger inactivity window for building several differently-shaped win-back campaigns.
- SMS recovery (Twilio) — a `send_sms` campaign action, with delivery-status tracking and opt-out handling.
- WhatsApp (Meta Cloud API) — a `send_whatsapp` campaign action sending pre-approved templates, with its own
  admin-managed template approval lifecycle, delivery-status webhook, and read-receipt tracking.
- Web Push notifications — a `send_push` campaign action delivering real browser/OS notifications (RFC 8291/8292,
  no vendor SDK), to every device a customer has subscribed from.
- RCS (Rich Communication Services) as a messaging channel — a `send_rcs` campaign action reusing SMS's own
  Twilio credentials.
- Price-drop / back-in-stock alerts — a customer/visitor watches a product from its PDP, two scan crons dispatch
  `price_drop`/`back_in_stock` campaign triggers on the first real change.
- Low-stock and social-proof PDP widgets, and a newsletter signup popup for anonymous visitors (with double opt-in
  through Magento's own "Need to Confirm" newsletter option).
- Stalled payment recovery — reminds a registered customer once about an order stuck in `pending_payment` past a
  configurable lead time (4 hours by default, before Magento cancels the order on its own).
- Churn-risk detection — a self-relative "drifting from their own order cadence" signal (median order interval,
  not a fixed inactivity threshold), usable as a segment/campaign condition and surfaced in the sales-rep digest.
- Birthday / signup-anniversary campaign trigger, firing once per calendar year — date of birth,
  registration date, or a customer's own first-order date.
- Wishlist abandonment reminder — the gap left between cart and browse abandonment, for items added to a
  wishlist with no order since.
- Zero-party-data surveys — an NPS prompt or a custom text/choice question, answered directly by the customer
  and usable as its own segment/campaign condition (`nps_score_at_least`/`nps_score_at_most`), including
  escalating a detractor response straight to the lead-routing engine via a campaign action.
- Gamified "spin the wheel" reward popup — a frequency-capped popup awarding one of several configured reward
  tiers, optionally minting a real single-use coupon.

**Loyalty & Referral**

- Time-limited coupons — a campaign's generated coupon can be valid for a set number of days (Ordo enforces it,
  since Magento doesn't check a single coupon's own expiry), with a "Coupon Expiring Soon" trigger to remind
  the customer before it runs out.
- Points-based loyalty program — customers earn points on every order and redeem them for a coupon, distinct
  from the existing order-count/spend-based loyalty tiers. A "My Points" page in the customer account shows the
  balance and history, redeems points with one click, and shows the customer's referral link.
- Digital loyalty wallet pass — an "Add to Google Wallet" button showing a customer's live points balance and
  tier as a scannable membership card.
- Gamified milestones — automatic customer tagging at a fixed order-count milestone (1st/5th/10th/25th/50th) or
  on reaching a loyalty tier, feeding the campaign engine's existing tag-based trigger.
- Double-sided referral rewards — both the referrer (on the referred customer's first purchase) and the referred
  customer (on signup) can be targeted by their own campaign trigger, with a duplicate-registration-IP signal
  flagging likely self-referral on the admin Referrals grid.

**Advertising & Analytics**

- Ad-audience sync to Google Ads, Meta, and TikTok — push a segment as a Custom Audience / engagement audience
  for retargeting or lookalike campaigns.
- GA4 / Meta Conversions API — two campaign actions reporting a conversion straight to Google Analytics 4's
  Measurement Protocol or Meta's Conversions API from the server, bypassing ad blockers.
- Automated anomaly alerts — a daily cron flags a campaign's revenue drop or conversion-rate outlier against its
  own trailing baseline.
- Weekly owner summary — a Monday email with the week's sends, orders and revenue after a message, the best and
  the weakest campaign, and open alerts (opt-in).
- Split-test winner selection — decided by click-through rate (default), conversion rate, or revenue.

**Shared foundation**

- Behavioral tagging — the segmentation primitive every trigger above reads or writes.
- Sales-rep signature on automated emails; a weekly digest groups inactive customers by rep.
- Lead routing — round-robin rep assignment by a configurable rule (customer attribute match), triggered from
  registration, a lead-score threshold crossing, or any campaign trigger via the `assign_lead_routing_rule`
  action.
- Campaign engine — a "when X happens and Y is true, do Z" rule engine, with conditions/actions as
  `di.xml`-registered plug-ins and a full REST service contract. A multi-step `delay_minutes` chain can set an
  exit condition re-checked before every delayed step, skipping the rest once satisfied (e.g. the customer
  already converted), and a campaign can hold out a configurable percent of matching customers from every
  action for true incremental-lift measurement against the sent group.
- Campaigns for guest orders — order campaigns can also run for orders placed without an account (opt-in).
  Consent comes from Magento's newsletter list, and a condition tells guests and customers apart.
- Segment blast — a one-time/scheduled "send this campaign to a segment" trigger: dispatches once
  per customer currently matching a chosen segment, optionally delayed to a future date/time,
  dispatched at most once ever per customer regardless of how many scans it takes to cover a large
  segment.
- "Joined a Segment" / "Left a Segment" campaign triggers — a campaign starts for each customer whose
  membership changed since the previous count of the segment.
- Segment form in plain sentences, with a "Count customers" button that also works on unsaved conditions
  (counted in the background) and a link to the list of matching customers.
- Bulk actions for everyone in a segment — add or remove a tag, give points, assign a sales rep or change
  the customer group, in the background. The same actions work in campaigns.
- Segment discounts — a "Customer is in Ordo segment" condition (is / is not) in Magento's own cart price
  rules, so a discount can go to one segment without generating coupons.
- Two-way conversations — an admin can reply directly to an inbound SMS/WhatsApp message from the
  Conversations grid, not just receive and tag it.
- Predictive send-time optimization — opt-in per `send_email` action, defers to each customer's own
  historically-best email open/click hour (email-only: the only channel with open/click data).
  Opens and clicks come from SendGrid's reports, or are counted by the store itself.
- Cookie consent for tracking — on-site tracking can wait until the visitor accepts cookies, in Magento's own
  notice or in another cookie tool.
- On-site behavior tracking — a dependency-free JS snippet turning page/product/category views into campaign-engine
  tags, with an optional bridge mirroring tracked events into a store's existing Google Tag Manager `dataLayer`,
  an exit-intent trigger for last-chance popups, and an on-site search trigger/condition for a query that returned
  no results.
- GraphQL storefront API — tracking, My Offers, My Segments, credit-limit status, price-watch and Web Push
  subscriptions, for a headless/PWA Studio storefront with no server-rendered Magento page. Thin wrappers over the
  same service classes the REST routes already call, so no logic is duplicated between the two.
- Admin UI — dashboard, campaign builder (editable [Drawflow](https://github.com/jerosoler/Drawflow) trigger(s) →
  conditions → actions canvas, multiple triggers per campaign, nested AND/OR condition groups), campaign calendar (trigger/action timing across all
  campaigns), free gift offer builder, reorder-cycles diagnostic grid.
- Reporting & analytics — RFM/lead scoring, a per-customer Customer 360 view (RFM, projected CLV, churn risk,
  loyalty, segment membership in one snapshot), revenue & channel analytics (with coupon-to-campaign
  attribution) and product performance, cross-campaign comparison, cohort retention (optionally narrowed to one
  acquisition campaign), and a daily purchase-funnel/drop-off report.
- Consent & preferences — per-channel/per-topic opt-out tracked admin-side (GDPR export/erase included), plus a
  self-service storefront/headless "Communication Preferences" page (REST + GraphQL) a logged-in customer can
  manage themselves — including their own message-frequency cap, always the tighter of it and the admin-wide
  cap — and a no-login one-click unsubscribe (RFC 8058) on every `send_email` send. Joining Magento's
  newsletter counts as consent to promotional email, leaving it takes the consent back.
- Sender Health — checks the SPF and DMARC records of the domain emails are sent from, and shows how many
  emails came back.
- No mail to dead addresses — once the mail provider (SendGrid) reports that an address does not exist, Ordo stops
  writing to it until the customer changes it.
- Health warning — a message at the top of the admin when Ordo's scheduled jobs stop running or its queued
  campaign work gets stuck, so a stopped cron doesn't go unnoticed.
- Send test mode — for a staging or test copy of a live store: every email goes to one test address and SMS,
  RCS, WhatsApp and push messages are only logged, so no real customer is contacted.

Every feature has its own config toggle under **Stores → Configuration → Ordo Automation** and its own cron job.

## Compatibility

- **Mage-OS** — installed from Packagist and tested on Mage-OS 4.2.0 (based on Magento 2.4.9) with PHP 8.5: setup,
  the admin pages, and a campaign started by a test order.
- **Hyvä** — every storefront-facing piece (on-site tracking snippet, Web Push service worker, popup/notification/
  survey widgets, the account-area "My Offers" page) is hand-written, dependency-free JavaScript and plain server-
  rendered HTML — no jQuery, Knockout, `x-magento-init`, or RequireJS module anywhere in `view/frontend/`, so none
  of it depends on Luma's JS stack. No separate `hyva-themes/*` compatibility module is needed. If your Hyvä
  theme's own `tailwind.config.js` purges unused classes, add this module's `view/frontend` directory to its
  `content` array so the few Tailwind utility classes in `offer/index.phtml` survive the build.
- **Multi-store** — config reads resolve the customer's own store (not Magento's ambient
  "current store"), and campaigns/segments/score rules can each be scoped to one or more
  websites via their own admin multiselect (empty selection = unscoped, matching every website).
  See `docs/adr/0013`/`0014`.

## Install

```bash
composer require michalper/ordo
bin/magento module:enable Ordo_Automation
bin/magento setup:upgrade
bin/magento cache:flush
```

To try Ordo without your own store, start [the demo store](demo/README.md): one Docker command gives you a store with
sample data and three campaigns.

### Before removing the module

Cart price rules are stored by Magento and stay after the module is gone. Rules that use something from this module then
fail, and carts with them. Before `composer remove`, delete or change every cart price rule that uses the "cheapest item
free" action or a segment condition.

## Documentation

- [ROADMAP.md](ROADMAP.md) — what's still open.
- [docs/CHANGELOG.md](docs/CHANGELOG.md) — implementation history.
- [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) — directory/class map.
- [VERIFICATION.md](VERIFICATION.md) — install/test checklist run against a real Magento instance.
- [API.md](API.md) — REST service contract reference, including read-only segments, segment
  membership and the message log for ERP/BI/CRM integrations.
- [CONTRIBUTING.md](CONTRIBUTING.md) — quality/testing requirements for changes.
- [GOVERNANCE.md](GOVERNANCE.md) — who decides what, and the bus-factor risk that implies.
- [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md) — community standards for this project's spaces.
- Localization: `i18n/` CSVs, keyed off `en_US.csv`. Shipped: `en_US`, `pl_PL` (native-reviewed), `de_DE`, `fr_FR`,
  `es_ES`, `it_IT`, `pt_BR`, `zh_Hans_CN`, `ja_JP`, `ru_RU`, `uk_UA`, `nl_NL`, `cs_CZ`, `ko_KR`, `tr_TR`, `ro_RO`,
  `hu_HU`, `sv_SE`, `sk_SK`, `sl_SI` (machine-translated, pending native review).

## License

Open Software License v. 3.0 (OSL-3.0) — see [LICENSE](LICENSE). Distributed via the Adobe
Commerce Marketplace, which requires OSL-3.0 and credit to Adobe, Inc. for extensions built on
Magento Open Source code — see [NOTICE](NOTICE).

Copyright (c) 2026 Michał Per.
