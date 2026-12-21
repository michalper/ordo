# Roadmap

What's still open — for shipped/stable features see [README.md](README.md), for implementation history/verification
detail see [CHANGELOG.md](docs/CHANGELOG.md) and [VERIFICATION.md](VERIFICATION.md), for the REST API reference see
[API.md](API.md), and the `Test/*/README.md` files.

Ownership split: B2B direction is scoped by the technical/architecture side (this repo's maintainer); B2C direction is
scoped from real hands-on marketing automation experience.

## GraphQL storefront API

Ordo has zero GraphQL coverage today — every customer-facing storefront touchpoint
(`Controller\Track\*`'s `tracker.js`-polled/posted endpoints, `Controller\Offer\*`) is a plain
frontend controller, and `etc/webapi.xml`'s REST routes are mostly admin/integration CRUD. A
headless/PWA Studio storefront can't call either shape the way it calls core Magento's own
GraphQL schema — it has no server-rendered page for `tracker.js` to load from, and no
`fetch()`-friendly cookie-based session the way a Luma tab has. This closes that gap, one
query/mutation at a time, each thin-wrapping the *same* underlying service class its existing
REST/frontend-controller equivalent already calls (no logic duplicated into the resolver).

Identity model: a logged-in customer is resolved from `ContextInterface::getUserId()` (Magento's
own GraphQL customer-token auth), not `Magento\Customer\Model\Session` — a decoupled frontend has
no PHP session cookie to carry. `visitorId` is always an explicit argument, same as
`Controller\Track\Poll`'s existing `resolveVisitorIdFromParam()` fallback (tracker.js already
can't rely on reading its own cookie cross-origin either).

Testing: a new `Test/GraphQl/` suite, same shape as `Test/Api/` (`AbstractGraphQlTestCase.php` —
raw HTTP POST to `/graphql`, real instance, no mocks, reusing `Test/Api`'s existing customer/admin
token acquisition) — not MFTF, for the same reason `Test/Api/README.md` already gives: a pure API
protocol has nothing browser-observable for Selenium to assert on.

- [x] **Phase 1 — core tracking** (the biggest PWA blocker; mirrors `tracker.js`'s own 4 calls) —
  shipped: `ordoTrackerPoll(visitorId: String): OrdoTrackerPoll`, `trackOrdoEvent`,
  `dismissOrdoNotification`, `submitOrdoSurveyResponse` (`etc/schema.graphqls`,
  `Model\GraphQl\Resolver\*`, `Test\GraphQl\TrackingApiTest`). Verified against a real running
  instance, not just unit tests: all 4 operations round-tripped over real HTTP, including a real
  customer-token-authenticated mutation that landed in the database and a real
  ownership-rejection for a mismatched identity. One real, non-obvious bug caught this way: a
  literal `{`/`}` inside an `@doc(description: "...")` string breaks Magento's `schema.graphqls`
  reader (a brace-balance pass ahead of the real GraphQL parser doesn't know about string
  literals) — not a GraphQL spec violation, a Magento-specific trap; avoid literal braces in any
  `@doc` description text.
- [x] **Phase 2 — My Offers** — shipped: `ordoOffers: [OrdoOffer]` (own query logic, scoped by
  `CustomerIdResolver` rather than `Block\Frontend\OfferViewModel`'s session-based one — see
  Phase 1's identity-model note), `extendOrdoOffer(offerId: Int!): OrdoExtendOfferOutput` and
  `ordoCreditLimit: OrdoCreditLimit` (both thin wrappers calling the *same*
  `Api\OfferManagementInterface::selfExtend()`/`Api\CreditLimitManagementInterface::getMyStatus()`
  the REST routes already call — no reimplementation). Verified against a real running instance:
  a real seeded offer row extended over real HTTP (expiry pushed back, then correctly refused at
  the configured extension cap), a real credit-limit read, and guest/not-found/already-maxed all
  producing the right response shape. One real, non-obvious finding from that verification: both
  reused services resolve the caller's identity via a DI-injected `UserContextInterface`, not the
  GraphQL `ContextInterface` the resolver itself receives — confirmed empirically (not assumed)
  that Magento populates it correctly for a GraphQL customer-token request too, same as it does
  for REST. But `CreditLimitManagementInterface::getMyStatus()`'s own guest guard
  (`$customerId === null`) doesn't fire for GraphQL, because `UserContextInterface::getUserId()`
  returns `0` for a guest, not `null` — unguarded, this fell through to a confusing "No such
  entity with customerId = 0" instead of an authorization error. Fixed in the resolver itself
  (`Model\GraphQl\Resolver\CreditLimit`), which now checks for a guest explicitly first, the same
  convention Magento's own core customer-aware resolvers use — see ADR 0032's update.
- [x] **Phase 3 — price-watch & push subscriptions** — shipped: `registerOrdoPriceWatch`/
  `unregisterOrdoPriceWatch`, `registerOrdoPushSubscription`/`unregisterOrdoPushSubscription`
  (the actual browser Push API subscription still has to happen client-side; this is just the
  "tell Ordo about it" half). All four are thin wrappers over the existing
  `PriceWatchSubscriptionManager`/`PushSubscriptionManager` services — `unregisterOrdoPriceWatch`
  is the first customer-facing transport for that one specifically, since no REST/controller
  route ever called it before. Verified against a real running instance: real register/unregister
  round-trips for both concerns, the SSRF-blocked-endpoint rejection, and the disabled-feature
  response shape. See ADR 0034 — this closes every phase of the GraphQL storefront API plan.

## Test coverage

- Ad-audience sync (`Cron\SyncAdAudiences`) has no test against a real Google Ads/Meta account — request/response
  logic is unit-tested via a fake `Curl`, but OAuth token exchange and Custom Audience creation/replace have never
  hit the real API. Attempting that verification found the Google Ads side's actual integration target had moved
  out from under it — `GoogleAdsSyncClient` migrated from the Google Ads API's now-effectively-retired
  `OfflineUserDataJobService` to the Data Manager API (three real, independent bugs fixed along the way: a sunset
  REST version, a dead partial-failure check, and a fire-and-forgotten long-running operation) — see
  `docs/adr/0035`. OAuth for the new `datamanager` scope is done (Data Manager API client id/secret/refresh
  token + Google Ads account id are configured against a real account). **Accepted as a permanent gap,
  not a pending task:** closing it end-to-end needs a Google Ads account with $50k+ lifetime spend —
  Google's own eligibility troubleshooter confirms Customer Match list creation is blocked below that
  threshold, independent of anything in this module — and that level of ad spend isn't realistic for this
  project. `ingestAudienceMembers` itself stays verified only via unit tests against a fake `Curl`; no
  real-account run against an actual Customer Match list is expected, now or later.
- `send_whatsapp`/WhatsApp templates have no test against a real Meta WhatsApp Business Account — same shape,
  template submission/approval polling/send have never hit a live WABA. Attempting that verification found and
  fixed one real bug: `WhatsAppSender`/`WhatsAppTemplateClient` were pinned to Meta Graph API `v20.0`, deprecated
  and removed 2026-09-24 — bumped to `v26.0`. **Accepted as a permanent gap, not a pending task:** generating a
  WhatsApp access token requires completing Meta's Business Login OAuth flow, which in turn requires the Facebook
  account to have at least one Facebook Page (confirmed root cause — every attempt failed with an empty
  `selected_business_id` in the OAuth callback, traced to "Twoje konto nie ma dostępu do żadnych stron na
  Facebooku" in Meta Business Suite). Tried on three different Meta apps (including one created via the classic,
  non-"use case" app-creation flow) with identical results, so this isn't an app-level bug. Creating a Facebook
  Page would very likely fix it, but the user has declined to create one — real-account verification of
  `send_whatsapp` stays untested for that reason, independent of anything in this module.
- The Google Wallet loyalty pass (`Model\Wallet\GoogleWalletPassLinkBuilder` and friends, see ADR 0062) has
  no test against a real Google Wallet Issuer account or a real device — the signing/payload-construction
  logic is fully unit-tested with a locally-generated, self-signed test RSA key
  (`Test\Unit\Model\Wallet\GoogleWalletJwtBuilderTest` signs a real JWT and verifies it with
  `openssl_verify()`), and `Test\Integration\LoyaltyWalletPassEndpointTest` proves the real DI wiring against
  a real customer/loyalty-ledger row, but nothing has ever handed a resulting save URL to an actual Google
  Wallet app on an actual phone. **Accepted as a permanent gap, not a pending task:** that needs enrolling in
  the Google Wallet Issuer program (Google Pay & Wallet Console business verification) — the same category of
  gated-credential blocker as the two Google Ads/WhatsApp rows above, not attempted here for the same reason
  neither of those has been retried.

### MFTF/scenario coverage

Full inventory: `Test/Mftf/SCENARIOS.md`. ~~Open rows: `AutoPickCampaignSplitWinner` (§28) and
`SendAbandonedCartFallbackReminders` (§11), unit-tested only, no MFTF/Integration yet.~~ — stale,
already closed by commit `4870131` (PR #239, 2026-09-26): both have real
`Test/Integration/AutoPickCampaignSplitWinnerTest`/`SendAbandonedCartFallbackRemindersTest`
(real DB rows, real cron `execute()`, only the outbound SMS/WhatsApp provider call faked) and are
marked ✅ in SCENARIOS.md's own §11/§28 rows and its "Suggested next batch" closing note. Neither
needs an MFTF test on top - same reasoning SCENARIOS.md already gives for `send_sms`/`send_push`/
`SyncAdAudiences`: no admin-rendered page or grid reflects a split-test winner decision or a
fallback SMS/WhatsApp send, so there's nothing browser-observable for MFTF to assert on; an
Integration test exercising the real scan/claim/dispatch path is the correct and complete coverage
for this shape. This bullet was left behind when PR #239 landed - nothing further to do here.

## GitHub issue #261 — PHP 8.3 / Hyvä / multi-store / performance

A real pre-adoption inquiry (`github.com/michalper/ordo/issues/261`, Wayfarer.cz) asking before
trying Ordo: production references, PHP 8.3 support, Hyvä frontend compatibility, multi-store
support, catalog-scale performance, and long-term maintenance. Working through points 2–5 with
actual code, not just a reply. Full gap analysis (3 parallel codebase scans) found the real work
is concentrated in multi-store; PHP 8.3 and Hyvä were mostly already fine or trivial.

1. ~~**PHP 8.3 floor**~~ — done (`fix(ci): pin rector to 2.8.3, lower PHP floor to 8.3`, commit
   `d56c026`): `composer.json` dropped to `>=8.3 <8.6`, the only 3 call sites using PHP-8.4-only
   `array_find_key`/`array_all`/`array_any` rewritten to plain `foreach`, `rector.php`'s
   `withPhpSets` switched to `php83`. Docs (`CLAUDE.md`, README badges, `USER-GUIDE.md`) updated.
2. ~~**Multi-currency revenue sum**~~ — done (`fix(multi-currency): sum base_grand_total, not
   grand_total`, commit `bae15b5`): `CampaignOutcomeLogger::getStats()` and
   `RfmCalculator::getMonetaryTotal()`/`getAggregatesForAllCustomers()` now sum
   `base_grand_total`, same reasoning as `CreditLimitCalculator`'s existing `base_total_due` use.
3. ~~**Hyvä**~~ — done: Ordo was already Hyvä-compatible by design (every storefront JS/controller
   is vanilla `fetch`/DOM, no jQuery/Knockout/`x-magento-init`/RequireJS anywhere under
   `view/frontend/`). Added Tailwind utility classes alongside the existing Luma ones in
   `offer/index.phtml` (inert on Luma, styles the same markup on Hyvä) and a `## Compatibility`
   section in `README.md`/`README.pl.md` plus `docs/marketplace/USER-GUIDE.md`'s Requirements,
   including the caveat that a Hyvä theme purging unused Tailwind classes needs this module's
   `view/frontend` added to its `tailwind.config.js` `content` array.
4. ~~**Multi-store store-scoped sends**~~ — done (`docs/adr/0013-store-scoped-customer-facing-sends.md`):
   `SendEmail`/`SendSms` and the `SendReorderReminders`/`SendWinBackEmails`/`SendOfferExpiryReminders`/
   `SendCreditLimitAlerts` reminder crons now resolve the recipient customer's own store (via new
   `Model\CustomerStoreResolver`, needed because `CustomerInterface::getStoreId()` has no return
   type and can come back as a numeric string - confirmed via a real integration-test `TypeError`)
   instead of Magento's ambient "current store" or an un-scoped config read.
   `SendAbandonedCartReminders` uses the abandoned quote's own store id directly.
   `Observer\HoldOrderForApproval::isOrderApprovalEnabled()` now also receives the order's own
   store id. `Cron\SendSalesRepDigest` is deliberately left as-is (see the ADR: it aggregates
   across potentially many different customers' stores into one per-rep digest, so there's no
   single customer store to resolve for it). Two integration test fixtures
   (`CampaignSendSmsActionTest`, `SendAbandonedCartFallbackRemindersTest`) needed a matching fix:
   they set `ordo_channels/sms/enabled` via `MutableScopeConfig::setValue(..., SCOPE_STORE)` with
   no explicit scope code, which only ever worked by coincidence against the previous, un-scoped
   production read.
5. ~~**Campaign/segment/score-rule website scoping**~~ — done, see
   `docs/adr/0014-website-scoping-link-tables.md`. `ordo_campaign`/`ordo_segment`/
   `ordo_score_rule` each got their own linking table (`*_website`), an admin multiselect
   (`Model\Config\Source\Website`, shared across all three), and a filter at the point each
   entity actually matches a customer — `CampaignDispatcher::filterByWebsite()`,
   `SegmentMemberResolver::filterByWebsite()`, `ScoreRuleEvaluator`'s own guard. Empty selection
   = unscoped (matches every website), the backward-compatible default for every entity that
   predates these tables — a deliberate departure from Magento core's own `salesrule_website`/
   EntityManager pattern, explained in the ADR.
6. **Performance — no code needed, just say so.** Every catalog-touching cron/controller already
   batches correctly (`CatalogFeedProductFetcher::fetchByPage()` at 500, `AbstractPriceWatchScanCron`'s
   `LIMIT` + rotating cursor, SKU autocomplete's `setPageSize(20)`). Worth stating in the issue
   reply, not worth any speculative code change.
7. ~~**Reply to #261 itself**~~ — done, posted. Covered all six original questions honestly
   (including #1, production references — still none — and #6, roadmap/maintenance), summarized
   the multi-store/performance work from items 2–6, and asked the reporter to actually try it
   against Wayfarer.cz (even a staging copy) since there's still no real production usage to point
   to. Issue left open — it's an active conversation waiting on their response, not something
   resolved to close.

## Admin UX

- ~~Add `exportButton` to `ordo_adminactionlog_listing.xml`, `ordo_cronrunlog_listing.xml`,
  `ordo_orderapproval_listing.xml`, `ordo_productfeedrunlog_listing.xml`~~ — already done (commit
  `dd42acaf`, PR #216, 2026-09-25); this bullet was stale bookkeeping, not an open gap.
- ~~Add responsive breakpoints to `campaign-form.css`, `segment-form.css`, `whatsapp-template-form.css`,
  `free-gift-offer-form.css`~~ — done for the two that actually have anything to adapt
  (`segment-form.css`, `free-gift-offer-form.css`): a new `@media (max-width: 1024px)` block in
  each trims the relevant columns' `flex-basis` values proportionally, so more of a flex-wrap row
  still fits on one line before wrapping. `campaign-form.css`/`whatsapp-template-form.css` have no
  multi-column layout at all (checked directly — neither file has a single `flex-wrap` rule), so
  there was nothing to add a breakpoint to. Checked at a real 950px browser window (not just read
  from the CSS): the conditions row itself stays within its content column with no horizontal
  overflow, before and after this change.
- ~~**Found while checking the above: every row in the Conditions `dynamicRows` list (both
  `ordo_campaign_form.xml`'s classic editor and `ordo_segment_form.xml`) is missing its own delete
  button entirely**~~ — done, and verified against the real running admin (not just read from the
  diff), which caught a second, more serious bug the button alone didn't surface. Added the same
  `<actionDelete>` element the Free Gift Offer form's Tiers list already had to both forms'
  conditions container (`ordo_campaign_form.xml`'s added even though that fieldset stays
  `visible: false` behind the Flow canvas, so the dynamicRows component is correct if it's ever
  shown again; the Actions list was out of scope for this bullet and left as-is). The button
  rendered in the right place but never actually deleted anything on a real click - confirmed with
  `elementFromPoint()` at the button's own center: `segment-form.css`'s existing
  `tr.data-row td:last-child` rule (pinning the delete button to the row's right edge) was matching
  a *different* field's `<td>` than the one holding the button. This row has ~24 dedicated fields
  (one per condition type, almost all collapsed to 0×0 by `switcherConfig`), and dumping every
  `<td>`'s own `data-index` in actual DOM order proved that order has nothing to do with the fields'
  declaration order in the XML or their own `sortOrder` - Magento positions each field visually via
  a separate `order` CSS value and leaves raw DOM child order to whatever sequence each field's own
  component finishes initializing in. `:last-child` happened to land on `match_mode` (sortOrder 16,
  nowhere near actually last) instead of the real `actionDelete` `<td>` (sortOrder 30), so
  `match_mode`'s own absolutely-positioned-on-top-by-that-same-rule column silently ate every click
  meant for the button beneath it. Fixed by matching `td:has(.action-delete)` instead of
  `td:last-child` (segment-form.css's three selectors touching that column) - verified by adding and
  removing rows at different positions (first, middle, last) in a real browser, confirming the
  right row's own data (not just the last one) is removed each time. The Free Gift Offer form's own
  Tiers/Products lists (2-3 simple fields, no `switcherConfig`) never hit this, since there's no
  field-count/async-init race for `:last-child` to get wrong there.
- ~~**`WhatsAppTemplate\Edit\SubmitForReviewButton`/`RefreshStatusButton` 404 when clicked**~~ —
  done. Same fix as `Shared\Edit\DeleteButton`/`EmailTemplateDraft\Edit\PublishButton` (see
  `docs/adr/0021-email-template-drafts.md`): both called `deleteConfirm('message', 'url')`
  (2 args), which navigates via a plain GET (`mage/adminhtml/globals.js`'s `setLocation()`); their
  controllers (`SubmitForReview`/`RefreshStatus`) implement `HttpPostActionInterface` only, so
  `app/etc/di.xml`'s HTTP-method map rejected the GET before it dispatched — a 404. Fixed by
  adding the third `{data: {}}` argument (`mage/dataPost.js`'s real-POST-with-form_key form).
  Verified in a real browser: both buttons now reach their controllers (`RefreshStatus` surfaces
  its own "nothing to refresh yet" business-logic message; `SubmitForReview` makes a real outbound
  Graph API call and surfaces *that* error) instead of 404ing.
- ~~No field anywhere documents what a WhatsApp template's `{{1}}`, `{{2}}`, ... positional
  placeholders actually mean for that specific template~~ — shipped: new nullable
  `placeholder_legend` text column on `ordo_whatsapp_template`, a free-text field on the
  WhatsApp Template edit form ("e.g. `{{1}} = first name, {{2}} = order number`"), and
  `Model\Config\Source\WhatsAppTemplateOptions` now appends it to the template's label wherever
  that option list is used — the `send_whatsapp` action's `template_id` picker in `Flow.php`'s
  canvas, the only consumer. Chose this over validating `params` count against the template's
  `{{N}}` count at save time (the other option this item originally floated): a count check
  catches a mismatch but still leaves the admin guessing what each slot *means*, which was the
  actual complaint. Verified against the real admin: a template saved with a legend shows
  `"Name (legend text)"` in the campaign canvas's own template dropdown.

## Large-store performance (audit, December 2026)

Remaining items from the audit of work that grows with store data (50k customers / 500k orders).
Done so far: reorder reminder prune guard, churn-risk segment cache, co-purchase index (ADR 0128),
Meta audience batches, funnel completed orders (ADR 0129), campaign comparison totals (ADR 0130),
loyalty report monthly totals (ADR 0131). Each item below: measure on the seeded sandbox first,
skip it if the problem doesn't reproduce.

- **CLV recompute pages with OFFSET** (`ClvCalculator::computeClvForAllCustomers()`): every page
  re-groups the orders it skips. Switch to keyset paging on `customer_id`.
- **Condition thresholds evaluated in PHP** where SQL could filter (segment/campaign conditions
  loading whole candidate sets).
- **Uncapped reminder crons and win-back customer loads**: some scans have no per-run cap or time
  budget and load customers one by one. Shared keyset generator + `RunTimeBudget`.
- **GDPR erase lookups by `customer_id`**: check every table erasure deletes from has an index on it.
- **Customer tags written row by row** (`CustomerTagManager`): batch inserts/deletes.
- **`in_array` over a growing list** in `AbstractCappedTriggerDispatchCron`: use a keyed lookup.
- **Attribution recalculation rescans** the same orders on every run (`AttributionCalculator`).
- **Anniversary / inactive-customer scans**: not yet verified as slow.
- **REST customer tags endpoint returns all rows unpaged**: not yet verified.
- **Campaign outcome log has no prune** (needs a decision): it is append-only and the dashboard
  summary still aggregates it live (~1 s at ~900k rows, behind a 60 s cache). Pruning needs
  per-campaign rollups first, so historic totals don't change.

## Documentation

- ~~GitHub Wiki (`github.com/michalper/ordo/wiki`, source staged in `docs/wiki/`) — needs native PL
  review.~~ — the `docs/wiki/` staging copy had drifted stale (last touched 2026-11-05) relative to
  the real, live wiki, which every edit since has gone straight to instead — removed it rather than
  resync it, since nothing actually reads from it. Audited the live wiki's PL/EN parity directly
  (heading-count check per page, every page bilingual except `Privacy-Policy.md`, now translated
  too) and backfilled several real gaps found along the way: the `customer_inactive`/
  `order_canceled`/`review_request_due`/`referral_converted` triggers, `generate_ai_content`, and
  the whole lead-routing/sales-rep-digest feature pair had zero wiki coverage.

## Candidate new features

Not prioritized against each other; listed for later scoping with the business/product side.

- ~~**Campaign template library**~~ — shipped, see `docs/adr/0020-campaign-template-library.md`.
  New `Model\Campaign\TemplateLibrary` + a gallery page (`Controller/Adminhtml/Campaign/Library.php`,
  reachable from the campaign grid's new "Browse Template Library" button) hand curated payloads
  straight to the existing `CampaignImporter::import()`. Only 3 of the 4 originally-named
  templates shipped — **win-back is not buildable with this engine's current primitives**:
  `recurring_schedule`/`scheduled_at` triggers fire once per campaign on a schedule with no
  `customer_id` in context at all (`Model\Campaign\ScheduledTriggerScanner::fire()`), so every
  per-customer condition/action on a template built that way would silently never fire. A working
  win-back template needs a new per-customer recency-based trigger primitive in the engine itself
  — real engine work, not something to fold into a template-library pass. Found and fixed a real,
  separate, pre-existing bug along the way: `ordo_campaign_importform_index.xml` and
  `ordo_segment_importform_index.xml` both had the wrong layout handle filename (an extra,
  incorrect `_index` suffix no other single-word-action layout file in this module has), so the
  "Import Campaign"/"Import Segment" pages' own upload form had never actually rendered through
  the real admin UI — caught only because copying that same (wrong) naming convention for this
  feature's own new page broke identically. Both renamed to the correct
  `ordo_campaign_importform.xml`/`ordo_segment_importform.xml`.
- ~~**Email template drafts**~~ — done, see `docs/adr/0021-email-template-drafts.md`. New
  `Model\EmailTemplateDraft` (table `ordo_email_template_draft`, one open draft per
  `email_template.template_id`, DB-enforced via a unique constraint) lets an admin edit a
  template's subject/content/styles separately from the live row `send_email` reads.
  `Controller\Adminhtml\EmailTemplateDraft\Publish` copies the draft onto the live template and
  saves it through the real `Magento\Email\Model\ResourceModel\Template` - the same
  save-through-core-resource-model trick `EmailTemplateVersion\MassRestore` already uses - so
  publishing automatically takes a fresh "before publish" snapshot via the existing
  `SnapshotEmailTemplateVersion` plugin when versioning is enabled, then deletes the draft row.
- ~~**Cross-campaign revenue/LTV comparison view, and cohort/retention analysis**~~ — done, see
  `docs/adr/0023-cross-campaign-comparison-and-cohort-retention-reports.md`. Two separate
  reports, not one page: `ordo/campaigncomparison/index` ranks campaigns against each other
  (sent/converted/conversion rate from `ordo_campaign_outcome_log`, revenue from the already-
  deduplicated `ordo_campaign_attribution`, avg. converted-customer CLV from
  `ordo_customer_clv_score`), and `ordo/cohortretention/index` groups registered customers by
  their first-order calendar month and tracks what share of each cohort placed another order N
  months later. Neither needed a new table or cron — both are pure live SQL over tables this
  module already writes, same philosophy as the revenue/channel analytics report. Cohort rows have
  no natural per-row entity (unlike every other report grid in this module), so
  `CohortRetention\Grid\Collection` is the one place that replaces its base `SearchResult`'s
  `FROM` clause outright instead of extending it with joins — flagged explicitly in the ADR as a
  deliberate one-off departure. Verified against the real admin, in Polish: both reports and their
  dashboard cards render with real data and fully translated labels (all 12 non-English locale
  CSVs updated, matching this module's established "every new UI string ships translated"
  discipline). Cohort-by-acquisition-campaign (not just by calendar month) was logged as open in
  the ADR's own Consequences section at the time — since closed, see `docs/adr/0029-cohort-by-acquisition-campaign.md`.

**The five items below are analytics/reporting gap ideas** (see issue #261 for the original
multi-store/performance thread this grew out of). Ordo's automation side (triggered sends,
segmentation, cross-sell via `ProductRecommender`, customer profiles via `Customer360`) is already
fairly complete; the real gap is on the analytics/reporting side, where Ordo's dashboard today is
operational (job health, campaign counts) rather than a BI view, and
`CampaignOutcomeLogger::getStats()` only gives per-campaign sent/converted/revenue, no breakdown by
coupon/channel/device/geography.

- ~~**Revenue/channel analytics report**~~ — done, see
  `docs/adr/0017-revenue-channel-analytics-report.md`. New read-only `ordo/revenueanalytics/index`
  report, one row per order: revenue, coupon code, the campaign credited with the conversion (if
  any — a `joinLeft` to `ordo_campaign_outcome_log`, deduped to one campaign per order since
  `markActed()` can credit an order to more than one), billing country/city (`sales_order_address`,
  never joined by this module before), and new-vs-returning (a derived `MIN(entity_id)`-per-customer
  subselect). Device was dropped, not faked — same reasoning as the product performance report's
  own per-visitor-funnel gap: nothing in this codebase or a stock Magento install tracks order-level
  device, and there's no join path to add it after the fact. Coupon-to-Ordo-campaign attribution was
  also a known gap at the time (`Model\CouponGenerator` marks a code identically to core's own
  mass-generator) — since closed, see `docs/adr/0028-coupon-to-campaign-attribution.md`.
- ~~**Product performance report**~~ — done, see `docs/adr/0015-product-performance-report.md`.
  Per-SKU views (materialized by a new incremental `Cron\CalculateProductPerformance`, since the
  source `ordo_visitor_event` rows are pruned after ~7 days) and purchases (live-joined from
  `sales_order_item`, never pruned) in a new read-only admin report
  (`ordo/productperformance/index`), with a store-wide abandon rate — not a per-visitor funnel,
  which the data model can't support honestly (no `visitor_id` on `sales_order` anywhere).
- ~~**Order-canceled trigger + recovery action**~~ — done: new `TRIGGER_ORDER_CANCELED` trigger,
  `Observer\DispatchOrderCanceledCampaigns` on Magento core's own `order_cancel_after` event
  (mirrors `DispatchOrderPlacedCampaigns`'s pattern; `CampaignDispatcher` needed zero changes,
  since trigger matching is fully data-driven). No new action class — `send_email` (optionally
  chained after `generate_coupon`) already covers a recovery/win-back send. New
  "Canceled Order Recovery" starter template in the admin Flow builder.
- ~~**Email open/click tracking**~~ — turned out mostly already done (schema, SendGrid Event
  Webhook handling, per-campaign open/click-rate reporting all shipped earlier, in `32a2955`); the
  only real gap was a segment/campaign condition reading that data, now done — see
  `docs/adr/0016-message-engagement-condition.md`. New `message_engaged` condition
  (`Model\Campaign\Condition\MessageEngaged`), usable from both the campaign Drawflow canvas and
  the segment editor.
- ~~**Message log retention policy**~~ — done. New `Cron\PruneMessageLog` (default 180 days,
  mirrors `Cron\PruneVisitorEvents`'s shape exactly) deletes old `ordo_message_log` rows;
  `ordo_message_log_event` rows are deleted automatically via that table's own `ON DELETE CASCADE`
  foreign key, no separate delete needed. New `Stores → Configuration → Ordo Automation →
  Communication Channels → Message Log Retention` config group
  (`Helper\Config::getMessageLogRetentionDays()`) — its own comment warns against setting it
  below a `message_engaged` condition's `within_days`, or that condition silently stops seeing
  older engagement once the backing rows are pruned.
- ~~**Group the condition-type dropdown into categories**~~ — done. Reported directly against a
  real screenshot: the segment editor's condition picker was one flat ~20-item `<select>` (`Has
  Tag`, `Order Total ≥`, `Opened/Clicked Campaign`, ...). `Model\Campaign\TypeLabels` gained
  `conditionCategory()`/`conditionCategoryOrder()` (4 categories: Tags & Behavior, Order &
  Purchase History, Score & Engagement, Segments — every registered type mapped, so the fallback
  "Other" bucket is unused today but still there for a future/custom type), and
  `Model\Config\Source\ConditionType::toOptionArray()` nests them into Magento_Ui's native
  `optgroup` binding shape (`Magento_Ui/js/lib/knockout/bindings/optgroup.js` — a nested array as
  a `value` is already a group header, zero new JS/UI component needed).
  `Model\Config\Source\ConditionTypeWithGroup`'s synthetic "Group" entry needed no change (still
  appends as a flat trailing option alongside the groups). The Drawflow Flow canvas's own
  condition palette is unaffected — it doesn't read `ConditionType` at all, it already has
  collapsible sections and a search box.
- ~~**Tag field as a select/autocomplete of real existing tags, not free text**~~ — done, see
  `docs/adr/0018-tag-field-multiselect.md`. Went further than the original ask: asked to choose
  between autocomplete-only and full multiselect, the user picked multiselect with a per-condition
  ANY/ALL match mode. `Has Tag`/`Visitor Has Tag`/`add_tag` all now use a removable-chip editor
  (`Ordo_Automation/js/tag-chip-editor.js`) with live autocomplete suggestions
  (`Controller/Adminhtml/Tag/Search.php`, a new shared endpoint deliberately NOT namespaced per
  feature — see the ADR for why) and free entry for a brand-new tag. `HasTag` migrated onto
  `BulkResolvableConditionInterface`, replacing a hardcoded switch arm in `SegmentMemberResolver`.
  Caught and fixed two real `Magento\Framework\DB\Select` API bugs along the way (a bare `DISTINCT`
  column string being quoted as a literal identifier; `having()` not being type-safe to chain) and
  a real saved-tags-don't-reload-on-edit bug in both `Model\Campaign\DataProvider` and
  `Model\Segment\DataProvider` — all confirmed against real data before shipping, not just reasoned
  about. One related gap found and deliberately NOT fixed in this pass, logged separately below:
  every select-type dedicated field (`tier`, `event_type`, `engagement_type`, and now `match_mode`)
  leaks its default value into every condition/action row's saved params regardless of that row's
  own type — pre-existing, harmless to correctness, but untidy.
- ~~**Dedicated-field merge leaks every select field's default into every row's params**~~ — done.
  `CampaignSaveProcessor`/`SegmentSaveProcessor`'s `normalizeRowParams()` used to merge a
  condition/action row's WHOLE set of dedicated field values regardless of the row's own type
  (Magento_Ui's dynamicRows always posts every field's current value regardless of
  switcherConfig visibility), so e.g. a `monetary_total_at_least` condition's saved params could
  pick up a useless `tier: "bronze"` key from an unrelated row's `<select>` default. Fixed with a
  `type => [relevant field names]` lookup (`CONDITION_FIELDS_BY_TYPE`/`ACTION_FIELDS_BY_TYPE`/
  `TRIGGER_FIELDS_BY_TYPE`), verified against every real condition/action class's own params
  reads, not just UI config (which turned out to be missing several registered types entirely).
  **Found a second, more serious bug the same way**: `send_whatsapp`'s `template_id`/`params` and
  `send_push`'s `title`/`url` were missing from the old flat field list *entirely* — since
  `campaign-flow-editor.js` renders only dedicated-field inputs for a type that has
  `getFieldsConfig()` descriptors (no `params_json` fallback), those four field names were
  silently dropped on every save, not just leaked — a `send_whatsapp`/`send_push` action
  configured via the Flow canvas never actually had its template/title/url persisted. Both bugs
  fixed together; verified against the real running admin (a crafted POST to the real
  `ordo/campaign/save` endpoint, not just unit tests): the leak is gone and
  `send_whatsapp`'s `template_id`/`params` now save correctly.
- ~~Five more free-text fields with the same "references real data, no autocomplete" shape the
  tag field had~~ — shipped, all five:
  - `event_key` ("SKU (optional)") on the `event_occurred` condition now gets the same
    autocomplete the `sku` field already had, in both `Flow.php`'s canvas and
    `ordo_segment_form.xml`/`ordo_campaign_form.xml`'s classic editors — one shared fix
    (`segment-sku-autocomplete.js`'s field-name regex now matches `[sku]` or `[event_key]`), two
    consumers.
  - `rule_id` ("Cart price rule") on `generate_coupon` and the content block's rule-based source
    is now a proper select, backed by a new `Model\Config\Source\CartPriceRuleOptions` (active
    rules that actually use a coupon code, excluding "No Coupon" rules). Wired into
    `ordo_campaign_form.xml`, `ordo_contentblock_form.xml`, and `Flow.php`'s canvas.
  - `category_id` in `ordo_contentblock_form.xml` now reuses the existing
    `Model\Config\Source\Category` source instead of a plain text input.
  - `template` ("Email template") on `send_email` is now a select, backed by a new
    `Model\Config\Source\EmailTemplateOptions` combining every XML-registered default template
    (`Magento\Email\Model\Template\Config::getAvailableTemplates()`, not scoped to this module)
    with every admin-saved/customized DB row. Wired into `ordo_campaign_form.xml` and `Flow.php`'s
    canvas.
  - `fallback_whatsapp_template_id` (`etc/adminhtml/system.xml`, Abandoned Cart Recovery) now
    reuses the existing `Model\Config\Source\WhatsAppTemplateOptions`, same as `send_whatsapp`'s
    own `template_id` field.

  Verified against the real running admin: created a real active, coupon-based cart price rule and
  confirmed it appears in both the Flow canvas's and the content block form's `rule_id`
  selects; confirmed the `send_email` canvas field lists both a DB-saved template and core XML
  defaults; confirmed `event_key`'s autocomplete fires a real `segment/productsearch` request and
  fills in a real SKU on selection, in the segment editor; confirmed the WhatsApp template system
  config field renders as a select with the translated label/comment. Caught along the way: the
  JS/CSV changes weren't visible in this `production`-mode sandbox until
  `setup:static-content:deploy -f pl_PL -a adminhtml` was re-run and `pub/static`'s stale copy was
  cleared — a plain `composer update`/cache-flush isn't enough for JS-side changes outside
  developer mode.
- ~~`campaign-flow-editor.js` has no i18n at all~~ — shipped (see ADR 0019): wrapped all 33
  hardcoded strings in `campaign-flow-editor.js` plus 2 in `tag-chip-editor.js`, and — found only
  by verifying against a real Polish admin session, not visible from the diff alone — fixed the
  much bigger pre-existing gap it exposed: every condition/action type label and condition-category
  group name (`Model\Campaign\TypeLabels`, 33 labels + 5 categories) had never been translated at
  all, plus 3 missing `TagMatchMode`/"Match" CSV rows from ADR 0018. 73 new phrase keys added
  across all 11 translated locale CSVs.
- ~~**Automated anomaly/insight alerts**~~ — done, see
  `docs/adr/0025-automated-anomaly-insight-alerts.md`. Scoped to per-campaign anomalies, not
  per-channel — channel isn't tracked at the campaign-outcome/attribution level at all (confirmed
  gap, same one ADR 0017 already flagged), so a channel-level alert would need a join the schema
  can't honestly support. New `Cron\DetectAnomalies` (daily) flags two things over a rolling
  7-day window vs. an equal-length trailing baseline: `campaign_revenue_drop` (a campaign's own
  revenue down ≥30% vs. its baseline) and `campaign_conversion_outlier` (a campaign's conversion
  rate ≥50% off its peers' average, either direction). Both gated behind a minimum sample size
  (default 20 sent) to avoid flagging noise on low-volume campaigns, and deduplicated via the
  existing `Model\Cron\ReminderLogStore::claim()` cooldown pattern (`SendCreditLimitAlerts`'s own
  mechanism) so the same campaign+alert-type pair won't re-fire inside its cooldown window. New
  read-only `ordo/anomalyalert/index` grid (mirrors `CronRunLog`'s - the simplest existing grid in
  this module) plus a dashboard stat card. All five thresholds are ordinary `Helper\Config` fields,
  not hardcoded — exactly so they can be retuned once there's real production data to calibrate
  against, the risk this item was originally deferred over.
- ~~**Per-topic preference granularity within a channel**~~ — done, see
  `docs/adr/0026-per-topic-consent-granularity.md`. Two fixed topics (`Model\ConsentTopic`:
  `Promotional`, `AccountUpdates`), a second opt-out register (`ordo_customer_consent_topic`)
  additive to the existing per-channel one — `ConsentManager::hasTopicConsent()` is true only when
  both say so, so every existing `hasConsent()` call site keeps working unchanged. The four
  `send_*` campaign actions gained an optional `topic` param (defaults to `Promotional`), and the
  five existing reminder crons/senders (win-back, abandoned cart, offer expiry → `Promotional`;
  credit limit alerts, reorder reminders → `AccountUpdates`) were switched onto the new
  topic-aware check with a fixed topic each — this is what actually gives a customer real control,
  not just new campaigns. Managed from a new "Topic preferences" card on the existing admin
  GDPR/Consent screen; no storefront self-service page, matching channel-level consent's own
  existing gap.
- ~~**Merge the three storefront poll endpoints**~~ — done, see
  `docs/adr/0024-merge-storefront-poll-endpoints.md`. The three GET controllers
  (`Controller\Track\{Popup,Notification,Survey}`) collapsed into one, `Controller\Track\Poll`
  (`GET /ordo/track/poll`), returning `{"popup", "notifications", "survey"}` in a single JSON
  body — each concern keeps its exact pre-merge semantics (popup/survey claim-once via
  `Model\Track\DeliveryClaimer`, notifications never claimed). `tracker.js`'s three
  `startPolling()` loops collapsed into one, gated by one `data-poll-enabled`/`data-poll-interval`
  pair (the interval is the minimum of whichever concerns are actually enabled, so none polls less
  often than its own admin-configured interval). `DismissNotification`/`SubmitSurveyResponse`
  (POST, state-mutating, triggered by an explicit click, never on a timer) were out of scope and
  untouched. Verified against the real running sandbox: loaded a real storefront page and
  confirmed, via the browser's own network panel, exactly one `/ordo/track/poll` request fires per
  tick instead of three, with the correct combined response body. `docs/wiki/API-Reference.md`
  (Polish and English) updated for the merged endpoint.
- ~~**Single catalog walk for all product feeds**~~ — done, see
  `docs/adr/0022-single-catalog-walk-for-product-feeds.md`. `FeedGeneratorInterface::generate(int
  $storeId): array` became three steps (`startFeed()`/`addProduct()`/`finishFeed()`), and new
  `Model\ProductFeed\ProductFeedRefresher` — now shared by `Cron\RefreshProductFeed` and
  `Controller\Adminhtml\ProductFeed\RefreshNow`, replacing their own duplicated double loop —
  walks `CatalogFeedProductFetcher::fetchByPage($storeId)` exactly once per store, offering each
  product to every enabled generator instead of each generator re-walking the whole catalog
  itself. A generator that throws mid-walk is dropped from that store's batch without disturbing
  the others, preserving the old "one format's failure doesn't affect another's cached feed"
  guarantee. Verified against the real sandbox, not just unit tests: enabled all three formats,
  ran the real cron against the real DB with MySQL's general query log on, and confirmed exactly
  one `catalog_product_entity`/`cataloginventory_stock_item` collection query per store (previously
  3) while all three feeds still cached correct, real content (`ordo_product_feed_cache`,
  `product_count` matching the real catalog) and the public feed route still served it
  (`/ordo/productfeed/index` → 200). Also added `CatalogFeedProductFetcherTest` (previously no
  dedicated test existed for the paging logic — it had only ever been exercised indirectly,
  duplicated across all three generators' own tests).

**The four items below came out of a competitive feature-gap pass** (comparing Ordo's shipped
surface against other marketing-automation tools' own public feature pages, then verifying each
candidate gap against this codebase before listing it — most of what was found, Ordo already has:
KPI dashboard, revenue/channel + product performance reports, cross-campaign comparison, cohort
retention, 20+ segmentation condition types, the full set of lifecycle emails, email open/click
tracking, and anomaly alerts are all already shipped, see the rest of this file). These four are
the ones that are genuinely still open, two of them already named elsewhere in this document as
known gaps.

- ~~**Coupon → campaign attribution.**~~ — shipped, see `docs/adr/0028-coupon-to-campaign-attribution.md`.
  New satellite table `ordo_coupon_campaign_log`, keyed by `coupon_id` (not `code`), populated by
  `CouponGenerator::generate()`'s new optional `campaignId` param from the `context['campaign_id']`
  `CampaignDispatcher::runActionsFrom()` already stamps. `RevenueAnalytics`'s report gains a
  separate `coupon_campaign_name` column joined through it.
- ~~**Cohort-by-acquisition-campaign grouping.**~~ — shipped, see
  `docs/adr/0029-cohort-by-acquisition-campaign.md`. An optional `acquisition_campaign_id` filter on
  `ordo/cohortretention/index` narrows the whole pipeline (not a post-hoc row filter) to customers
  whose first order is attributed to that campaign via `ordo_campaign_attribution`, picking the
  highest-`attributed_revenue` touch per order (MySQL `ROW_NUMBER()`) to keep retention-rate math
  single-assignment.
- ~~**Per-customer recency trigger primitive.**~~ — shipped, see
  `docs/adr/0030-customer-inactive-campaign-trigger.md`. A new `customer_inactive` trigger
  (`Cron\DispatchCustomerInactiveCampaigns`, nightly) with its own per-trigger `days` field gives
  the Flow builder the composable, per-customer entry point the campaign template library item
  above found missing — a store can now build several differently-shaped win-back campaigns at
  different inactivity windows, independent of `Cron\TagInactiveCustomers`/`SendWinBackEmails`'s
  existing single, fixed-threshold email.
- ~~**Purchase funnel / drop-off report.**~~ — shipped, see `docs/adr/0031-purchase-funnel-report.md`.
  Twice declined before in the product performance/revenue-channel reports' own per-SKU/per-order
  shape (no `visitor_id` on `sales_order`) - closed with a differently-scoped funnel instead,
  joining `ordo_visitor_event` to orders via `customer_id`, scoped to registered customers
  consistently across every stage (not just the last one, or the drop-off percentages would be
  meaningless). New `checkout_start` event (`window.ordoTrack('checkout_start')`, same
  theme-integration-point pattern `product_view`/`category_view` already use);
  `Cron\CalculateFunnelMetrics` materializes daily counts into `ordo_funnel_daily_stats` before
  `ordo_visitor_event` is pruned, at a 2-day settling lag so a same-day login has time to be
  stitched back onto that day's earlier browsing first.

**The five items below came out of a 2026-11-08 brainstorm on where Ordo still has real gaps**,
checked one by one against the actual codebase before listing (several ideas floated in that
session turned out to already be shipped — loyalty tiers, wishlist tracking, NPS scoring, the
referral program, and `browse_abandoned` itself all already existed and are not re-listed here).

- ~~**GTM dataLayer bridge.**~~ — shipped, see `docs/adr/0036-gtm-datalayer-bridge.md`. `tracker.js`
  now optionally mirrors every tracked event onto `window.dataLayer` so a store's existing GTM
  container can build audiences from Ordo's own event taxonomy without this module's ad-audience
  sync (itself gated on real-account access most small stores won't have).
- ~~**Exit-intent popup trigger.**~~ — shipped, see `docs/adr/0037-exit-intent-trigger.md`. A new
  `exit_intent` trigger (anonymous-only, same context shape as `visitor_tag_added`) fires once per
  page load from a `mouseout`-based listener in `tracker.js`, gated by its own
  `tracking > exit_intent_enabled` toggle. Reuses the existing `Show Popup` action and its
  frequency cap unchanged - no new action type needed.
- ~~**Birthday/anniversary campaign trigger.**~~ — shipped, see
  `docs/adr/0038-customer-anniversary-campaign-trigger.md`. New `customer_anniversary` trigger
  (`Cron\DispatchCustomerAnniversaryCampaigns`, daily) fires once per calendar year for a
  registered customer whose `customer_dob` or account registration date matches today's
  month+day, picked per campaign via the trigger's own `date_source` field - one trigger type
  covers both birthday and signup-anniversary campaigns, not two separate ones. Keyed by
  (`customer_id`, `campaign_id`, `fired_year`) rather than `customer_inactive`'s cooldown-days
  shape, since a birthday/anniversary can only genuinely recur once a year. Verified against the
  real sandbox, not just unit tests: a real campaign + real customer with `dob`/registration date
  backdated to match today, dispatched through the real `CampaignDispatcher`, a real `add_tag`
  action applied, and a second same-day/same-year run correctly not re-firing.
- ~~**Social proof widget on PDP.**~~ — shipped, see `docs/adr/0039-social-proof-widget.md`. New
  `window.ordoRenderSocialProof(sku, containerSelector)` theme integration point - same shape as
  the existing `window.ordoTrack()`/`window.ordoSubscribeToPriceWatch()`, no new layout XML or PDP
  block, since this module has never injected into `catalog_product_view.xml`. Backed by a real,
  live `COUNT(*)` against today's `ordo_visitor_event` rows for that SKU (not
  `ordo_product_performance`'s all-time total, which has no date bucket to answer "today" at
  all), gated by a configurable minimum view count below which nothing is shown at all.
- ~~**GA4/Meta Conversions API campaign actions.**~~ — shipped, see
  `docs/adr/0040-ga4-meta-conversions-api-actions.md`. Two new actions, `send_ga4_event`/
  `send_meta_conversion_event` - NOT built on `SendWebhook` as originally framed here, once
  reading that class showed its always-signed, always-one-URL shape can't actually carry either
  platform's own required payload/auth. Each posts directly to GA4's Measurement Protocol or
  Meta's Conversions API with that platform's own exact shape, closing the loop between Ordo's
  segmentation and a store's ad platforms without needing a verified ad-audience sync account.
- **TikTok ad-audience sync** — implemented, see `docs/adr/0041-tiktok-ad-audience-sync.md`.
  Checked the originally-flagged risk directly against TikTok's own docs before writing any code:
  no ad-spend/account-age eligibility wall was found (unlike Google Ads Customer Match) - the
  real gate is a discretionary TikTok for Developers app review (2-14 days, no guaranteed
  approval), now submitted and pending. `Model\AdAudience\TikTokSyncClient` is implemented,
  unit-tested, and verified with real (unauthenticated) calls against TikTok's actual live
  endpoints - which caught two real mistakes the published OpenAPI spec would have shipped with:
  `Access-Token` only works as a request header, not the spec's documented query parameter, and
  every response is HTTP 200 regardless of success/failure (real errors only show up in the
  body's own `code` field). Two remaining details (the response field name for the new audience
  id, and the raw upload file's exact content format) are honestly flagged in the class's own
  docblock as still not confirmed against a real, authenticated account - to verify once the app
  review clears, the same bar every other ad-platform integration here was held to.

A fresh 2026-11-09 brainstorm round produced 5 more candidates. Two turned out to already exist and
were dropped before any code was written: browse-abandonment (`TRIGGER_BROWSE_ABANDONED`/
`Cron\SendBrowseAbandonmentReminders` already covers it, full MFTF) and product recommendations
inside campaign emails (`Model\Campaign\Action\AddProductRecommendations` already reuses
`Model\Recommendation\ProductRecommender`) — the research that produced this batch checked
README.md/ROADMAP.md's own written feature lists but didn't grep the actual trigger constants/
action classes directly, which is how both were missed initially.

- ~~**Low-stock PDP widget.**~~ — shipped, see `docs/adr/0042-low-stock-widget.md`. Same shape as
  the social proof widget (ADR 0039): `window.ordoRenderLowStock(sku, containerSelector)`,
  `Controller\Track\LowStock`, real qty via `Model\Track\ProductStockChecker`
  (`StockRegistryInterface`, no MSI awareness - this module uses none anywhere else).
- ~~**Email-capture popup for anonymous visitors.**~~ — shipped, see
  `docs/adr/0043-email-capture-popup.md`. Turned out not to need a real admin-side popup builder
  after all - five plain `system.xml` fields (same minimalism `exit_intent_enabled` already uses)
  was enough, since the existing "Show Popup" campaign action's own "admin authoring" is itself
  just text fields too. Subscribes through Magento's own real newsletter subscription and tags the
  visitor (`newsletter_signup`), reusing the existing `visitor_tag_added` trigger wiring entirely -
  zero new campaign-engine plumbing.
- ~~**Points-based loyalty/rewards program.**~~ — shipped, see
  `docs/adr/0044-loyalty-points-program.md`. A new, ongoing earn/redeem points balance, distinct
  from the existing `Model\LoyaltyTierCalculator` (pure tier derivation, no points, no table).
  Fixed-tier redemption via the existing `Model\CouponGenerator`/cart-price-rule mechanism, not a
  continuous points-to-currency conversion - a store wanting several redemption tiers needs a
  follow-up iteration. Points earned on an order are never clawed back on cancellation/refund - a
  documented v1 gap, not an oversight.

**A fresh 2026-11-12 brainstorm round, checked against established marketing-automation, loyalty, and
subscription-commerce platforms' own public feature pages before writing anything here.** Several raw
candidates from that research were dropped before being listed, because grepping the actual codebase (not
just README.md/ROADMAP.md's own text) showed they already exist: two-way SMS/WhatsApp consent handling
with mandatory STOP-keyword revocation (`Model\Conversation\InboundMessageProcessor`,
`StopKeywordDetector` — already unconditional, not a gap); wishlist-add tracking
(`Observer\TrackWishlistAdd`, the `event_occurred` condition); campaign/subject-line split testing
(`AutoPickCampaignSplitWinner`); and local-LLM content generation for personalized copy
(`Model\Campaign\Action\GenerateAiContent`, a self-hosted Ollama call, no external AI vendor dependency).
Gift-card-based rewards were also considered and dropped for a different reason, not already-shipped: the
Gift Card product type isn't available on Magento Open Source at all (Commerce-only), so there's no
storefront primitive for this module to hook into, the same kind of platform ceiling ADR 0008 already
hit for Commerce SaaS/App Builder.

- ~~**Gamified loyalty milestones.**~~ — shipped, see
  `docs/adr/0046-gamified-loyalty-milestones.md`. New `Cron\TagLoyaltyMilestones` tags a customer the
  moment they cross a fixed order-count milestone (1st/5th/10th/25th/50th order) or reach a Silver/Gold
  tier — no new trigger type or table, just the existing idempotent `CustomerTagManager::addTag()` and
  the `tag_added` trigger already fire for it.
- ~~**Churn-risk segmentation condition.**~~ — shipped, see
  `docs/adr/0045-churn-risk-segmentation-condition.md`. New `churn_risk_at_least` condition and its
  own `Model\ChurnRisk\ChurnRiskCalculator`, generalizing `ReorderCycleAtRisk`'s self-relative
  "drifting from their own baseline" signal to every customer with at least 2 orders — a
  customer-level median order interval, not `ReorderCycleAtRisk`'s per-(customer, sku) one, so an
  irregular or mixed-basket buyer who would never get a detected reorder cycle is now reachable
  too.
- ~~**Stalled/failed payment recovery.**~~ — shipped, see `docs/adr/0047-stalled-payment-recovery.md`.
  New `Cron\SendStalledPaymentReminders` (hourly) reminds a registered customer once about an order
  sitting in Magento's own `pending_payment` state past a configurable lead time, with deliberately
  hedged email copy ("if you've already paid, there's nothing more to do") since this module can't
  distinguish an abandoned online-gateway checkout from an offline method awaiting manual confirmation.

**A fresh 2026-11-12 brainstorm round (second pass, after the churn-risk/milestones/stalled-payment
batch above shipped), checked against established marketing-automation, loyalty, and CDP platforms'
own public feature pages before writing anything here.** Carries over the same constraint the prior
round's rejected candidate established: nothing here lets the module itself place or charge an order
on a customer's behalf without them actively confirming that specific transaction — a few raw ideas
from this round's research (subscription-loyalty hybrids, auto-replenishment) were excluded on sight
for exactly that reason, not re-litigated. Two other raw candidates were dropped as already-shipped,
found by grepping the actual code rather than trusting README/ROADMAP text: AI-generated per-customer
content (`Model\Campaign\Action\GenerateAiContent`, a local-Ollama action already reading dispatch
context) and next-order-date prediction (`Cron\CalculateReorderCycle`'s own `next_expected_date`
column).

- ~~**Double-sided referral rewards.**~~ — shipped, see
  `docs/adr/0048-double-sided-referral-rewards.md`. New `referral_signed_up` trigger, published
  from `Observer\RedeemReferralCode` targeting the *referred* customer the moment their signup is
  actually recorded — the mirror image of the existing `referral_converted` trigger, which still
  only targets the referrer once a real purchase happens.
- ~~**RCS as a messaging channel.**~~ — shipped, see `docs/adr/0049-rcs-as-a-messaging-channel.md`.
  New `send_rcs` action and `ConsentChannel::Rcs` case, reusing SMS's own Twilio Account SID / API
  Key credentials and all of `SendSms`'s channel-agnostic consent/quiet-hours/frequency-cap
  plumbing — only a Messaging Service SID config field is new.
- ~~**Surface CLV and churn-risk on Customer 360.**~~ — shipped, see
  `docs/adr/0050-customer360-clv-churn-risk.md`. `Customer360SnapshotBuilder` now wires
  `ClvCalculator::getProjectedClv()`/`ChurnRiskCalculator::getChurnRiskRatioForCustomer()` into
  the existing snapshot - zero new calculation logic.
- ~~**WhatsApp read-receipt tracking.**~~ — shipped, see
  `docs/adr/0051-whatsapp-read-receipt-tracking.md`. `Controller\WhatsApp\Webhook` now writes a
  `MessageLogEvent::TYPE_READ` row for Meta's "seen" receipt instead of silently dropping it,
  making `message_engaged` usable for WhatsApp sends with zero resolver changes.
- ~~**Split-test winner is decided by click-through rate only, never by revenue.**~~ — shipped,
  see `docs/adr/0053-split-winner-revenue-metric.md`. New `Model\Config\Source\
  AbTestDecisionMetric` config choice (CTR/conversion rate/revenue, defaults to CTR) -
  conversion rate/revenue read from the existing `CampaignOutcomeLogger::getStats()` data, not a
  new ledger.

**A fresh 2026-11-12 brainstorm round (third pass), checked against established marketing-automation,
loyalty, and CDP platforms' own public feature pages before writing anything here.** Several raw
candidates were dropped as already-shipped or out of reach, found by grepping the actual code rather
than trusting README/ROADMAP text: GA4/Meta Conversions API event scope (`Model\Campaign\Action\
SendGa4Event`'s `event_name` param already defaults to, but isn't hardcoded to, "purchase" — already
generic); on-site search/no-results tracking was considered but not listed as a candidate below, since
it would need a new `Controller\Track\*` event end to end rather than extending something that already
half-exists; subscription/auto-replenishment ideas were excluded on sight per the standing no-auto-charge
constraint, not re-litigated.

- **"HELP" keyword auto-reply for SMS/WhatsApp** — considered, deliberately dropped. Real gap
  (`Model\Conversation\StopKeywordDetector`'s `KEYWORDS` list has no `HELP`, and
  `InboundMessageProcessor` never sends a reply of its own), but it's a US carrier/CTIA
  compliance nicety, not something that fixes a bug or drives value for most stores running this
  module outside the US — and closing it would mean `InboundMessageProcessor` taking on direct
  `SmsSenderInterface`/`WhatsAppSender` dependencies (today it's channel-agnostic, only ever
  revoking consent) just to send one low-value reply. Not worth the added coupling. Revisit only
  if a US-specific compliance push makes this concrete.
- ~~**Churn-risk customers never reach the sales-rep digest.**~~ — shipped, see
  `docs/adr/0052-churn-risk-sales-rep-digest.md`. New `Cron\TagChurnRiskCustomers` mirrors
  `TagReorderCycleAtRiskCustomers`'s exact add-then-clear-on-recovery shape, and
  `SendSalesRepDigest` now groups by it too, alongside inactive/reorder-at-risk.
- ~~**No storefront or headless self-service channel/topic preference center.**~~ — shipped, see
  `docs/adr/0054-storefront-consent-preferences.md`. `ConsentPreferencesManagementInterface` is
  the one service every transport calls: `GET/PUT /V1/ordo/consent-preferences/mine*` REST
  routes, `ordoConsentPreferences`/`setOrdoConsent`/`setOrdoConsentTopic` GraphQL, and a plain
  "Communication Preferences" page under the storefront customer account nav
  (`Controller\Consent\*`), closing the gap `docs/adr/0026-per-topic-consent-granularity.md`
  named in its own Consequences section. Along the way, found and fixed a genuine Magento WebAPI
  limitation (undocumented as far as this module's own research turned up): a bare
  `array<string, bool>` return shape doesn't survive REST output serialization correctly — string
  keys get silently dropped and nested arrays come back as literal JSON-encoded strings instead of
  objects. Fixed by giving every nested shape its own typed `Api\Data\*Interface`
  (`ConsentChannelPreferenceInterface`), not a generic array map — see the ADR.

**A fresh 2026-11-13 brainstorm round (fourth pass), checked against established marketing-automation,
loyalty, and CDP platforms' own public feature pages before writing anything here.** Several raw
candidates were dropped as already-shipped, found by grepping the actual code rather than trusting
README/ROADMAP text: loyalty-points expiration (`Cron\ExpireLoyaltyPoints`), tiered/VIP loyalty benefits
(`Model\LoyaltyTierCalculator`, the `loyalty_tier_at_least` condition), non-purchase point-earning
(`Model\Campaign\Action\AddPoints` is already a generic action attachable to any trigger, not
order-only), A/B variant splitting plus auto-winner decision (`Model\Campaign\SplitVariantSelector`/
`SplitWinnerCalculator`/`Cron\AutoPickCampaignSplitWinner`), predictive CLV/churn scoring
(`Model\ClvCalculator`, `Model\ChurnRisk\ChurnRiskCalculator`), send-time optimization
(`Model\Campaign\SendTimeOptimizer`), a generic outbound/inbound webhook integration point
(`Model\Campaign\Action\SendWebhook` + `Controller\Webhook\Receive`), and a visual branching/delay
journey builder (the Flow Drawflow canvas plus `delay_minutes` chaining). No candidate this round needed
a Commerce-only primitive, a paid third-party account this project lacks, or touched the standing
no-auto-charge constraint.

- ~~**Referral program has no fraud/duplicate-identity signal.**~~ — done, see
  `docs/adr/0056-referral-fraud-signal.md`. `Observer\RedeemReferralCode` now captures the referred
  customer's registration IP (`RemoteAddress`, same pattern `OrderApprovalManagement` already uses)
  and `ReferralManager::recordSignup()` flags (`ordo_referral.duplicate_ip_flag`) a signup whose IP
  matches another referred signup already recorded under the *same referrer* — a stronger, self-
  contained farming signal than comparing against the referrer's own IP (which nothing captures
  anywhere, and would leave every existing referrer permanently uncheckable). Detect and surface, not
  block: the referral is still recorded either way, flagged on a new read-only admin grid
  (`ordo/referral/index`) plus a dashboard stat card, same precedent `Model\Anomaly\AnomalyAlert`
  already set for a weak-but-real signal.
- ~~**A delayed campaign action chain fires its later steps even after the customer already
  converted.**~~ — done, see `docs/adr/0055-campaign-chain-exit-condition.md`. A campaign now has an
  optional `exit_conditions` JSON column (AND-joined, same `{type, params}` shape as an entry
  condition), re-checked by `CampaignDispatcher::resumeScheduledAction()` on every resume — first
  delayed step or a later one, since that method is the single resume entry point for all of them —
  and if satisfied, the rest of the chain is skipped instead of run unconditionally. Zero exit
  conditions configured (every pre-existing campaign) behaves exactly as before. v1 admin surface is
  a single JSON textarea on the classic campaign form, not a Flow-canvas node — an honestly-documented
  gap, see the ADR's Consequences.
- ~~**No holdout group — every campaign send is measured against itself, never against a true no-send
  control.**~~ — shipped, see `docs/adr/0057-split-test-holdout-group.md`. New admin-configurable
  `ordo_campaign.holdout_percent` (0-100, default off), checked once in
  `CampaignDispatcher::runCampaign()` right after conditions pass and before any action runs (not
  per-action like `QuietHoursGate`/`FrequencyCapGate` — the roadmap bullet's own framing on that point
  turned out to be inaccurate, see the ADR), via a new `Model\Campaign\HoldoutSelector` mirroring
  `SplitVariantSelector`'s own deterministic crc32-bucket technique. A held-out customer is logged into
  `ordo_campaign_outcome_log` with a new `is_holdout` flag (`CampaignOutcomeLogger::logHeldOut()`)
  instead of ever reaching an action; `getStats()`/`getStatsForWindow()` now exclude those rows so a
  holdout customer never counts as sent, and a new `getHoldoutStats()` computes the holdout group's own
  organic conversion rate for comparison — data-only for v1, no new admin grid (see the ADR for why).
- ~~**`send_email` has no one-click unsubscribe — only a logged-in storefront preference center.**~~ —
  shipped, see `docs/adr/0058-email-one-click-unsubscribe.md`. `Model\Email\UnsubscribeTokenManager`
  issues a stateless, signed HMAC token (`EncryptorInterface::hash()`, keyed by the installation's own
  crypt key — no new table, no admin secret to configure) verified with zero DB lookup by the new
  no-login `Controller\Email\Unsubscribe` (GET and RFC 8058 `List-Unsubscribe-Post` on the same action),
  which calls `ConsentManager::setConsent()` directly. `SendEmail` now sets both
  `List-Unsubscribe`/`List-Unsubscribe-Post` headers (`Plugin\Email\EmailMessageUnsubscribeHeaderPlugin`,
  same `EmailMessageInterfaceFactory` interception seam as the existing Message-ID plugin) and injects
  an `unsubscribe_url` template var (`Model\Email\UnsubscribeContext`, same shared-context shape as
  `SalesRepEmailContext`) — `campaign_generic.html` renders it as a visible footer link. Deliberately
  scoped to `send_email` only, not the reminder crons/sales-rep digest outside the campaign engine — see
  the ADR for why, and for why this needed no rate limiting unlike the order-approval token it borrows
  its token-link shape from.

**A fresh 2026-11-14 brainstorm round (fifth pass), checked against established marketing-automation,
loyalty, and CDP platforms' own public feature pages before writing anything here.** Several raw candidates
were dropped as already-shipped, found by grepping the actual code rather than trusting README/ROADMAP
text: post-purchase review-request automation (`Cron\ScanReviewRequestDue`, trigger-only shape a store
wires any action onto); a curated campaign starting-point gallery (`Model\Campaign\TemplateLibrary`,
`Controller\Adminhtml\Campaign\Library`); segment-to-CSV export for ad platforms this module doesn't
integrate with directly (`Controller\Adminhtml\Segment\Export`); email bounce/spam-complaint/unsubscribe
handling and status-downgrade protection (`Controller\Email\StatusCallback`'s `unsubscribe`/
`group_unsubscribe`/`spamreport` mapping, `MessageLog::STATUS_SUPPRESSED`, `MessageLog\StatusDowngradeGuard`);
and a selectable attribution model (first-touch/time-decay) — `Model\Campaign\AttributionCalculator`'s own
docblock already weighs those alternatives against its chosen equal-weight linear model and explains why
it picked linear, so re-raising this would just re-litigate a deliberate, already-documented decision, not
close a gap. No candidate below needs a Commerce-only primitive or touches the standing no-auto-charge
constraint; one flags a real third-party credential gate explicitly, per the research directive, rather
than silently assuming it away.

- ~~**No wishlist-abandonment reminder — only cart/browse abandonment are periodic scan-and-dispatch
  triggers.**~~ — done, see `docs/adr/0059-wishlist-abandonment-reminder.md`. New
  `Cron\SendWishlistAbandonmentReminders` scans Magento core's own native `wishlist`/`wishlist_item`
  tables (not `ordo_visitor_event`, which Magento's native Wishlist module doesn't write to) for items
  added more than a configurable `delay_days` ago with no non-canceled `sales_order_item` row for that
  exact SKU placed since, dispatches a new `TRIGGER_WISHLIST_ABANDONED` (`wishlist_abandoned`) campaign
  trigger, and claims via a new `ordo_wishlist_abandoned_reminder_log` table the same way every other
  reminder cron here avoids double-sends. New "Wishlist Abandonment" `system.xml` group mirrors "Browse
  Abandonment"'s own field shape.
- ~~**The only "survey" primitive is a hardcoded 0-10 NPS score, not a general zero-party-data
  question.**~~ — shipped, see `docs/adr/0061-zero-party-survey-question.md`. `ordo_survey_prompt` gained
  three nullable columns (`question_type`, `choices`, `response_text`) on the same claim/deliver/respond
  lifecycle; `NpsSurvey`/`NpsScoreAtLeast` are completely untouched, and a new, separate `generic_survey`
  action (`Model\Campaign\Action\GenericSurvey`) asks a free-text or multiple-choice question, with a new
  `survey_response_equals` segment/campaign condition (`Model\Campaign\Condition\SurveyResponseEquals`)
  reading the customer's most recent answered row *for that specific question text* — unlike
  `NpsScoreAtLeast`, which reads the most recent answered row overall, since NPS has one implicit question
  concept and a generic survey question doesn't. Real end-to-end round trip (action → claim → respond →
  condition, including a downstream campaign gated on the real answer) is proven in
  `Test/Integration/GenericSurveyScenarioTest`. **Known gap, not yet closed:** `tracker.js`'s own
  `renderSurvey()` still only renders the legacy 0-10 NPS widget — a `question_type`-aware storefront
  widget (free-text input / choice buttons) plus the matching `TrackerPollReader`/`submitOrdoSurveyResponse`
  GraphQL field additions to carry `question_type`/`choices` to the browser is real, separable follow-up
  work (see the ADR's Consequences); `Controller\Track\SubmitSurveyResponse` already accepts and validates
  a real `response_text` answer today for any caller that posts one.
- ~~**Close the `generic_survey` storefront gap flagged above — `tracker.js`'s `renderSurvey()` still only
  renders the legacy 0-10 NPS widget, nothing for a `question_type` of `text`/`choice`.**~~ — done, see
  `docs/adr/0064-generic-survey-storefront-widget.md`. `renderSurvey()` now branches on
  `question_type`: a free-text input for `"text"`, one button per offered choice for `"choice"`, the
  unchanged legacy 0-10 row otherwise. `Model\Track\TrackerPollReader::resolveSurvey()` now returns
  `question_type`/`choices` (split into an array), and the GraphQL `submitOrdoSurveyResponse` mutation
  gained an optional `responseText` arg mirroring the REST transport's own branching (`score` widened
  from `Int!` to `Int`, a non-breaking change).
- ~~**No gamified, randomized-reward popup — `ShowPopup` is a single static headline/body/CTA, never a
  weighted prize selection.**~~ — shipped, see `docs/adr/0063-gamified-reward-popup.md`. `ShowPopup`'s
  params gain an optional `reward_tiers` array of `{label, weight, coupon_rule_id}` entries; a new
  `Model\Campaign\RewardTierSelector` picks one with a real, re-rolled-per-delivery random weight (not
  `SplitVariantSelector`'s sticky-per-customer determinism — the ADR explains why that class was the wrong
  fit despite the superficially similar shape), and a tier with a `coupon_rule_id` gets a real coupon
  minted via the existing `Model\CouponGenerator`. Frequency-capped by `ShowPopup`'s own existing cap, so a
  visitor can't just keep re-spinning. `view/frontend/web/js/tracker.js` renders a brief spin reveal and a
  copyable coupon code, dependency-free.
- ~~**Inbound SMS/WhatsApp replies can only be viewed, never answered, from the admin.**~~ — shipped,
  see `docs/adr/0060-two-way-conversation-replies.md`. A new `Model\Conversation\OutboundReplySender`
  (a sibling of `InboundMessageProcessor`, which stays receive-only and untouched) re-checks consent via
  `ConsentManager`, then calls `SmsSenderInterface`/a new `WhatsAppSender::sendFreeform()` directly based
  on the original inbound row's own channel, and writes the reply back as a new `ordo_conversation_message`
  row. `Controller\Adminhtml\ConversationMessage\Reply` (POST, reusing the existing `conversation_message`
  ACL resource) is the only caller. A new `direction` column (default `inbound`, zero backfill needed) lets
  the grid render both directions — a plain "Reply" row action plus a small server-rendered inline form,
  not a knockout modal — and `Test\Integration\OutboundReplySenderTest` proves the real send/consent wiring
  with only the two provider calls faked at the transport tail.
- ~~**Digital loyalty wallet pass (Apple Wallet / Google Wallet).**~~ — closed, Google Wallet only (see
  ADR 0062 for why Apple Wallet was deliberately left out of v1): `Model\Wallet\GoogleWalletLoyaltyObjectBuilder`/
  `GoogleWalletJwtBuilder`/`GoogleWalletPassLinkBuilder` build and RS256-sign a real "Save to Google Wallet"
  link from `Model\LoyaltyPointsManager`'s balance and `Model\LoyaltyTierCalculator`'s tier, no vendor SDK -
  same precedent `Model\Push\WebPushCrypto`/`VapidTokenBuilder` set for Web Push. Exposed both on the
  storefront "My Offers" page (`Controller\LoyaltyWalletPass\Google`) and over REST
  (`GET /V1/ordo/loyalty-wallet-pass/google`). Real on-device verification against a real Google Wallet
  Issuer account remains a permanent, accepted gap - see this file's own "Test coverage" section below.
  Apple Wallet itself stays open as a future candidate if the Apple Developer Program gap ever closes.

**A fresh 2026-11-22 brainstorm round, checked against current marketing-automation/CDP platform
feature sets, with every candidate grepped against the actual codebase (`Api/Data/CampaignTriggerInterface.php`,
`Controller/Track/*`, `view/frontend`, `Model/ConsentManager.php`) before being listed, not trusted from
README/ROADMAP prose alone.**

- ~~**One-time/scheduled "blast" campaign to a segment.**~~ — shipped, see
  `docs/adr/0075-segment-blast-campaign-trigger.md`. New `segment_blast` trigger
  (`Cron\DispatchSegmentBlastCampaigns`, every 5 minutes) resolves a trigger's own `segment_id` via
  the existing `SegmentMemberResolver` and dispatches per customer through the unchanged
  `CampaignDispatcher::dispatchScheduledTrigger()` - no new action/condition type needed. An
  optional `scheduled_at` param delays the first dispatch to a future date/time; a new
  `ordo_segment_blast_trigger_claim` table (same one-dispatch-per-pair-forever shape
  `ordo_review_request_log` already uses) guarantees at most one dispatch ever per
  (customer, campaign) pair. Deliberately not a frozen point-in-time snapshot - the segment is
  re-resolved live on every scan, so a customer joining the segment after the blast started still
  receives it on a later scan; see the ADR's Consequences for why a two-phase snapshot design was
  considered and rejected as unjustified v1 complexity.
- ~~**On-site search tracking (including "no results").**~~ — shipped, see
  `docs/adr/0076-search-no-results-campaign-trigger.md`. New `search_no_results` trigger, wired
  exactly like `exit_intent` (`Controller\Track\Event` fires a Magento event, observed by a new
  `Observer\DispatchSearchNoResultsCampaigns`) - but unlike that anonymous-only trigger,
  `customer_id` rides along whenever the request is authenticated. `window.ordoTrack('search_no_results',
  queryText)` is a theme-integration point (no automatic hook into Magento's own search-results
  page - its `num_results` is only reliably known as a side effect of template rendering, not a
  server-side signal this module could observe instead). No schema change needed - the search
  query text fits the existing generic `event_key` slot on `ordo_visitor_event`, immediately
  usable as a segmentation condition via the existing `event_occurred` condition with zero new
  condition code.
- ~~**Real-time post-purchase/thank-you-page cross-sell widget.**~~ — done, see
  `docs/adr/0082-thank-you-page-cross-sell-widget.md`. Same theme-integration-point shape as
  `ordoRenderSocialProof`/`ordoRenderLowStock` - `window.ordoRenderCrossSell(orderId,
  containerSelector)`, backed by a new `Controller\Track\CrossSell` that reuses
  `Model\Recommendation\ProductRecommender`/`ProductRecommendationRenderer` wholesale (zero new
  recommendation logic or client-side rendering - the server returns the same email-grade HTML
  grid, set directly as the container's innerHTML). `order_id` is never trusted on its own
  (a public, unauthenticated GET endpoint): it's only honored when it matches
  `CheckoutSession::getLastRealOrderId()`, closing a real IDOR-shaped gap this feature would
  otherwise have opened. Verified end-to-end against a real running instance (MFTF, a real
  checkout through to the thank-you page): a real best-seller-fallback recommendation rendered
  for the order just placed, and a different, valid order id belonging to another customer's
  session was correctly refused.
- ~~**Explicit SMS/WhatsApp marketing-consent capture at checkout.**~~ — done, see
  `docs/adr/0083-channel-consent-capture-endpoint.md`. New `window.ordoCaptureChannelConsent(channel,
  consented)` theme-integration point - the theme adds its own checkbox wherever it has a UI
  moment for one (a checkout SMS/WhatsApp consent checkbox next to the phone field is the
  motivating case, but nothing here is checkout-specific) and wires its `onchange` to this one
  call, which posts straight to `Controller\Track\CaptureChannelConsent`. Deliberately NOT a
  native Magento checkout UI component (a real reference implementation,
  `Magento\CheckoutAgreements`, runs to 6+ JS files and its own layout XML for one checkbox) -
  asked the user directly and confirmed the lighter, already-established "theme calls a
  documented function" shape over a first-of-its-kind checkout layout customization. Scoped to
  logged-in customers only (`ConsentManager` is entirely `customer_id`-keyed - a guest checkout
  has no customer entity to attach a preference to), also an explicit user decision. No new
  consent primitive - delegates to `ConsentPreferencesManagementInterface::setMyChannelConsent()`,
  the same service the storefront "Communication Preferences" page and REST/GraphQL already call.
  Verified against a real running instance (MFTF): a real logged-in customer's SMS opt-in,
  opt-out, and a different channel (WhatsApp) opt-in all wrote the expected real
  `ordo_customer_consent` row.

Considered and dropped in the same pass: a cross-channel/global frequency fatigue cap (already shipped,
`Model/Campaign/FrequencyCapManager.php`, channel-agnostic by design); subscription/auto-replenishment and
gift-card-based rewards (hit the standing no-auto-charge constraint and the Gift Card
Commerce-only-primitive ceiling respectively, not re-litigated here).

- ~~**Geo/country segmentation.**~~ — done, see `docs/adr/0084-country-campaign-segment-condition.md`.
  A full audit of the 22 registered condition types found zero that match on a customer's own
  country/region - a store running campaigns/segments across more than one country had no way to
  target or exclude by it at all. New `country_in` condition, matching against
  `customer_grid_flat.billing_country_id` (the same denormalized, indexed column Magento's own
  admin customer grid already filters/searches on) rather than resolving the customer's
  default-billing address by hand. Params are a comma-separated list of ISO codes (same
  established "free-text list, no widget" shape `Action\SendWhatsApp`'s own `params` field
  already uses) rather than a new multi-value picker widget - the canvas editor has no such
  widget today and building one would be considerably more code for the same result.

- ~~**UTM/acquisition-source segmentation.**~~ — done, see
  `docs/adr/0085-acquisition-source-capture.md`. Turned out to be a capture gap, not a matching
  one: the existing `tag`/`visitor_tag` conditions already express "came from Google" against
  any free-text tag string once one exists - nothing captured `utm_source`/`utm_campaign` at
  all. `tracker.js`'s new `captureAcquisitionSource()` reads them off the landing URL
  automatically (same tier as `page_view`, no theme integration needed) and tags on the first
  occurrence (not VisitorAggregator's usual repeated-threshold path - a UTM param only ever
  appears once per real ad click). Verified end-to-end against the sandbox: a real logged event
  → immediate visitor tag → re-attributed and re-aggregated through the real login-stitching
  pipeline → the existing `HasTag` condition correctly matched the resulting customer tag, with
  zero new condition class.

**A fresh 2026-11-28 brainstorm round, checked against current marketing-automation/loyalty-platform
feature trends, with every candidate grepped against the actual codebase
(`Api/Data/CampaignTriggerInterface.php`'s 22 `TRIGGER_*` constants, `Observer/Dispatch*Campaigns.php`,
`etc/db_schema.xml`'s `ordo_loyalty_points_ledger`) before being listed, not trusted from README/ROADMAP
prose alone.** Most of what current research surfaces — AI-driven message personalization, zero-party
data capture folded into loyalty progression, real-time behavior-driven triggers, gamification mechanics
like spin-to-win, CDP-style unified identity, predictive churn/CLV scoring — is already shipped under a
different name, see the rest of this file. Vague "agentic AI"/"autonomous journey optimization" framing
from vendor marketing has no concrete, implementable primitive behind it and wasn't turned into a
candidate for that reason, the same bar `generate_ai_content`'s own local-only design already set. A
"login/engagement streak" gamification mechanic was considered and dropped: confirmed via `grep` that no
streak concept exists anywhere in this codebase, but it would duplicate the signal
`Cron\TagLoyaltyMilestones`'s order-count milestones and the spin-the-wheel popup (ADR 0063) already give,
for a consecutive-period bookkeeping cost (missed weeks, timezone boundaries) out of proportion to the
marginal engagement lever it adds. No candidate below needs a Commerce-only primitive, a paid third-party
account this project lacks, or touches the standing no-auto-charge constraint.

- ~~**Order-shipped / delivery notification trigger.**~~ — shipped, see
  `docs/adr/0086-order-shipped-refunded-triggers.md`. New `order_shipped` trigger
  (`Observer\DispatchOrderShippedCampaigns` on core's own `sales_order_shipment_save_after`), context
  carrying `shipment_id`/`tracking_numbers`/`carrier_titles` alongside the usual order-level keys,
  guarded against re-firing when an existing shipment is merely resaved later (e.g. a tracking
  number added after the fact) — the same trap `DispatchOrderPlacedCampaigns` already documents for
  `sales_order_save_after`, applied to a different entity.
- ~~**Order-refunded / credit-memo-issued trigger.**~~ — shipped, same ADR. New `order_refunded`
  trigger (`Observer\DispatchOrderRefundedCampaigns` on core's own
  `sales_order_creditmemo_save_after`), context carrying `creditmemo_id`/`refund_total` as separate
  keys from the order's own `order_total` — deliberately not overloading it, since every other
  order trigger's `order_total` means the order's `base_grand_total`, not a refund amount. Both new
  observers extend a new shared `Observer\AbstractDispatchOrderSubEntityCampaigns`, the same
  "extract once two near-identical observers exist" precedent `AbstractDispatchOrderCampaigns`
  already set.
- ~~**Loyalty points liability & redemption report.**~~ — shipped, see
  `docs/adr/0088-loyalty-points-liability-report.md`. New `ordo/loyaltypointsreport/index` report,
  one row per calendar month (earned/redeemed/expired, net, a running `outstanding_liability`
  total via `SUM() OVER (ORDER BY month)`, and a `redemption_rate` left `null` rather than `0` for
  a month with nothing earned) — pure read-only SQL over the existing `ordo_loyalty_points_ledger`,
  no new table or cron.

**A fresh 2026-11-28 brainstorm round (second pass, same day), checked against current
marketing-automation/loyalty/CDP platform coverage (prebuilt lifecycle email templates, omnichannel
dashboards, gamified/flexible loyalty rewards, loyalty-as-platform framing), with every candidate
grepped against the actual codebase — `Api/Data/CampaignTriggerInterface.php`'s trigger constants,
`Model/Campaign/Action/*`, `Model/LoyaltyPointsManager.php`, `Model/Customer360/*` — before being
listed, not trusted from README/ROADMAP prose alone.** Vague "AI campaign generation from a single
prompt" claims from vendor marketing were not turned into a candidate for the same reason past
rounds already rejected similarly-framed "agentic AI" ideas: no concrete, implementable primitive
behind them. An "organic social engagement capture" idea (turning social-platform engagement into
email subscribers) was considered and dropped on sight, not re-litigated in detail: it would need
the same Meta Business/Instagram Graph API app-review path this project has already hit a wall on
twice (Google Ads Customer Match's spend threshold, WhatsApp Business Login's Facebook Page
requirement — see this file's own "Test coverage" section), so proposing it again would just invite
a third identical dead end. No candidate below needs a Commerce-only primitive, a paid third-party
account this project lacks, or touches the standing no-auto-charge constraint.

- ~~**Found a real, previously-undetected mistake in this file's own history while checking the
  loyalty-points area for gaps**~~ — the mistake is explained in this file's own earlier text
  (the 2026-11-13 brainstorm round (fourth pass) wrongly cited `Model\Campaign\Action\AddPoints` as
  already covering non-order loyalty-point-earning, when it actually awards the unrelated
  lead-scoring score); the gap it found is now shipped, see
  `docs/adr/0089-add-loyalty-points-campaign-action.md`. New `add_loyalty_points` campaign action
  (`Model\Campaign\Action\AddLoyaltyPoints`) and a new `LoyaltyPointsManager::awardBonus()` method
  let a store run a signup-bonus campaign (`customer_registered` trigger), a referral bonus
  distinct from `generate_coupon` (`referral_converted`/`referral_signed_up` triggers), or a
  time-boxed "double points this weekend" promotion (`segment_blast`/`scheduled_at` trigger),
  none of which this module could build before despite the points program itself (ADR 0044) being
  otherwise complete.
- ~~**Loyalty points are expiring without any warning to the customer.**~~ — shipped, see
  `docs/adr/0090-loyalty-points-expiring-reminder.md`. New `Cron\SendLoyaltyPointsExpiringReminders`
  scans `ordo_loyalty_points_ledger` for `type = earn`, `expired_at IS NULL` rows inside a
  configurable `expiry_warning_days` window of the real expiry cutoff, dispatches a new
  `loyalty_points_expiring` trigger (once per ledger row, with that row's own `at_risk_points` in
  context) claimed via a new `ordo_loyalty_points_expiring_reminder_log` table, same
  scan→claim→dispatch shape every other reminder cron in this module already uses.
- ~~**Customer 360 has no chronological touchpoint timeline for the one customer it's open on.**~~ —
  shipped, see `docs/adr/0087-customer360-touchpoint-timeline.md`. New
  `Model\Customer360\CustomerTouchpointReader::getTimeline()` merges `ordo_message_log`/
  `ordo_message_log_event`/`ordo_campaign_outcome_log` into one chronological sent/opened/clicked/
  read/converted history for one customer, rendered as a new "Touchpoint timeline" card on the
  existing Customer 360 page — no new table, cron, page, or layout handle.

**A fresh 2026-11-28 brainstorm round (sixth pass), checked against current cart-recovery and
zero-party-data preference-center trends, with every candidate grepped against the actual codebase
(`Api/Data/CampaignTriggerInterface.php`'s trigger constants, `Model/Campaign/Condition/*`,
`Model/Campaign/Action/*`, `Cron/DispatchCustomerAnniversaryCampaigns.php`,
`Helper/Config.php`'s frequency-cap methods) before being listed, not trusted from README/ROADMAP
prose alone.** No candidate below needs a Commerce-only primitive, a paid third-party account this
project lacks, or touches the standing no-auto-charge constraint.

- ~~**`cart_abandoned` conflates two different signals current cart-recovery tooling treats as
  separate: never started checkout vs. started checkout and dropped.**~~ Shipped, see
  `docs/adr/0092-checkout-abandoned-trigger.md`. New `checkout_abandoned` trigger, dispatched by
  `Cron\SendCheckoutAbandonmentReminders`, capped per quote.
- ~~**`customer_anniversary`'s `date_source` has no "first order" option - only `dob`/`registration`.**~~
  Shipped, see `docs/adr/0091-customer-anniversary-first-order-date-source.md`. New `first_order`
  `date_source` value, keyed off `MIN(sales_order.created_at)` per customer.
- ~~**A detractor NPS/survey response has no way to reach a human.**~~ Shipped, see
  `docs/adr/0093-nps-detractor-lead-routing-escalation.md`. New `nps_score_at_most` condition +
  `assign_lead_routing_rule` action.
- ~~**No per-customer self-service message-frequency preference - only an admin-wide cap.**~~
  Shipped, see `docs/adr/0094-customer-frequency-preference.md`. New `ordo_max_messages_per_window`
  customer attribute (not a `ordo_customer_consent` column - see that ADR for why);
  `FrequencyCapManager::hasCapacity()` takes the tighter of the admin cap and the customer's own
  value.

**A fresh 2026-11-29 brainstorm round, this time checked hard against the actual codebase before
listing anything** - several ideas that looked like gaps at first (cross-campaign frequency
capping, progressive 80%/100% credit-limit alert thresholds, a generic webhook campaign action, a
CLV-based segment/campaign condition) turned out to already be shipped
(`Model\Campaign\FrequencyCapManager`, `Cron\SendCreditLimitAlerts`,
`Model\Campaign\Action\SendWebhook`, `Model\Campaign\Condition\ClvAtLeast`) once actually grepped
for, so they're deliberately not listed below - only genuinely confirmed-open items are.

- ~~**Segment condition groups only nested one level deep, a pure UI/save-processor limitation,
  not a limit of the evaluation engine itself.**~~ Shipped, see
  `docs/adr/0095-arbitrarily-deep-condition-groups.md`. `GroupWalker` already recursed to
  unbounded depth (fuzz-tested); `segment-group-modal.js`'s `readTypeOptions()` just excluded
  `"group"` from a nested row's own Type dropdown, and `SegmentSaveProcessor`/`DataProvider`
  weren't recursive to match. Now both are. Campaigns are unaffected - no group UI exists there at
  all (see the Drawflow item below).
- ~~**A campaign using `send_sms`/`send_whatsapp`/`send_push` saved with no validation that channel
  is actually configured.**~~ Shipped: `Model\Campaign\UnconfiguredChannelActionsChecker` adds a
  non-blocking warning at campaign-save time, using `Helper\Config::isSmsFullyConfigured()`/
  `isWhatsAppFullyConfigured()`/`isPushFullyConfigured()` ("enabled" alone isn't enough).
- ~~**The Setup Guide dashboard banner becomes unreachable once every step is done.**~~ Shipped in
  #562: a real Ordo Automation > Setup Guide menu entry (`etc/adminhtml/menu.xml`).
- ~~**No group-of-conditions concept exists anywhere in the campaign Flow (Drawflow) editor**~~
  Shipped, see `docs/adr/0098-flow-editor-condition-groups.md`. A "Group (nested AND/OR)" condition
  node holds its own AND/OR rows (nesting allowed); saving shares `Model\Condition\GroupRowNormalizer`
  with segments, and dispatch already evaluated `group` rows via `GroupWalker`.
- ~~**No GraphQL exposure of segment membership for a headless/PWA storefront.**~~ Shipped:
  `ordoMySegments` (only segments an admin marked customer-facing), see
  `docs/adr/0096-graphql-my-segments.md`.
- ~~**Possible optimization: a shared condition-result cache within one campaign-dispatch tick.**~~
  Measured 2026-12-15 and rejected. Dev sandbox, one `order_placed` dispatch, extra campaigns all
  asking the same three conditions (the best case for a cache), in a rolled-back transaction:
  12 campaigns - 79 queries / 310 ms, a cache would save 18 queries / 2.7 ms; 52 campaigns -
  189 queries / 371 ms, a cache would save 98 queries / 18.8 ms (~5%). Those savings assume every
  condition is evaluated; a real AND list stops at the first false one, so they'd be smaller.
  Each condition query is an indexed lookup (~0.2 ms), and dispatch runs in the queue consumer,
  not the request path. Not worth a cache's staleness risk - e.g. one campaign's `add_tag`
  changing the next campaign's `tag` condition within the same tick. Re-measure only if a store
  runs hundreds of campaigns on one trigger.
- **Order contains product / category condition (`order_contains_sku` / `order_contains_category`).**
  "Bought a coffee machine → descaling guide in 30 days." `purchased_sku` is a lifetime check, so it
  also matches every later unrelated order. Every order trigger already publishes `order_id`
  (`Observer/AbstractDispatchOrderCampaigns.php`); no condition reads it. Reuse
  `Model/Purchase/PurchasedProductResolver`'s query narrowed to one order. Effort S.
- **Assign customer group action (`assign_customer_group`).** Move a customer into e.g. a
  Wholesale/VIP group once lifetime spend passes a threshold, unlocking Magento group prices and
  cart rules. Pairs with `monetary_total_at_least` / `clv_at_least`. `customer_group_is` exists,
  nothing can change the group. Changes pricing only, never places or charges an order. Effort S.
- **Minimum price-drop condition (`price_drop_at_least_percent`).** Price-drop alerts fire on any
  drop, even 0.01. `Cron/ScanPriceDropAlerts` already puts `old_price`/`new_price` in context; no
  condition reads them. Effort S.
- **"Already reviewed" condition, optionally a `review_submitted` trigger.**
  `Cron/ScanReviewRequestDue`'s docblock says a store can skip customers who already reviewed "with
  a campaign condition", but none exists. Condition on Magento's `review`/`review_detail` by
  customer (optionally the order's products): S. Trigger on review save (thank-you + loyalty points
  via `add_loyalty_points`) needs a soft dependency on `Magento_Review`: M.
- **Loyalty points balance condition (`loyalty_points_balance_at_least`).** "You have 640 points,
  come use them." `loyalty_tier_at_least` reads the lead score, not the spendable ledger. Wrap
  `LoyaltyPointsManager::getBalance()`, default threshold = redemption cost. Same PR: an
  at-least condition on the `at_risk_points` context key `SendLoyaltyPointsExpiringReminders` already
  sets. Effort S.
- **Order payment method / shipping method / coupon used condition.** COD → SMS confirmation, bank
  transfer → payment instructions, carrier X → its tracking page, welcome-coupon first order →
  full-price nurture. Same `order_id`-from-context lookup as above; `order_shipped` already
  publishes `carrier_titles`, unread. Effort S.
- **"Has NONE of these tags" mode on the tag condition.** Today needs a segment + `not_in_segment`
  workaround. Add `none` to `Model/Config/Source/TagMatchMode`, handle in `HasTag`; segment bulk
  side needs "all minus tagged" or must fail closed. Effort S.
- **Invoice paid trigger (B2B).** Thank-you / sales-rep note / `paid-on-time` tag when a payment-
  terms invoice is paid. Observer on `sales_order_invoice_pay` on top of
  `AbstractDispatchOrderSubEntityCampaigns` (same base as shipment/credit memo). Effort S.
- **Duplicate campaign button.** 30- vs 90-day variants of one flow, or an A/B copy, without
  export/import or rebuilding a Flow by hand. One admin controller reusing the Export/Import
  logic in memory, copy saved disabled as "(copy)". Effort S.
- **Campaign active-from / active-until dates.** A Black Friday campaign that switches itself on and
  off. Two nullable columns on `ordo_campaign`, form fields, a filter in `CampaignDispatcher` next to
  `filterByWebsite()`. Decide whether delayed steps already queued stop after the end date (exit
  conditions, ADR 0055, are the precedent). Effort M.
- **"Why didn't this customer get it?" campaign check.** Admin panel on the campaign form: enter an
  email, see pass/fail per condition and group plus holdout, frequency cap and consent - read-only,
  sends nothing. Today a skipped campaign leaves no trace. Reuses `ConditionPool` and
  `SearchesCustomerByEmailTrait`. Effort M.
