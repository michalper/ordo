# Ordo Automation — REST API reference

Every endpoint below is wired into `etc/webapi.xml` and covered by `Test/Api/` (see
`Test/Api/README.md`).

Every flow a native Magento admin/storefront would drive is also reachable over REST, with one
exception: order-approval tokens, delivered only by email, matching a "click to approve" link's
trust model.

## Authentication

Two token types, matching who's allowed to call what:

- **Admin token** (`POST /rest/V1/integration/admin/token` with `username`/`password`) — for
  every `Ordo_Automation::campaigns` / `Ordo_Automation::config`-scoped route below. Send as
  `Authorization: Bearer <token>`.
- **Customer token** (`POST /rest/V1/integration/customer/token`) — only for the self-extend
  offer endpoint.
- **Anonymous** — only the order-approval decision endpoints (`.../approve`, `.../reject`).
  Possession of the one-time token in the URL *is* the credential; no `Authorization` header is
  sent or checked, the same trust model as the email link it mirrors.

## Page size

A list endpoint called without `searchCriteria[pageSize]` returns every row, as Magento's own do.
For the message log of a busy store that is a very large answer (148,000 rows: 40 MB, 8 seconds), so
always send a page size:

```http
GET /rest/V1/ordo/message-log?searchCriteria[pageSize]=100&searchCriteria[currentPage]=1
```

To enforce it for every integration, use Magento's own setting: Stores → Configuration → Services →
Magento Web API → Web Api Input Limits. Set "Enable Input Limits" to Yes, "Default Page Size" (used
when a call sends none) and "Maximum Page Size" (a larger one is refused with a 400). It applies to
all REST lists of the store, not only Ordo's, and "Default Page Size" does nothing while the limits
are off.

## Campaigns

Full CRUD. ACL resource: `Ordo_Automation::campaigns` (admin token).

| Method | Path                                     | Service method                            |
|--------|------------------------------------------|-------------------------------------------|
| GET    | `/V1/ordo/campaigns?searchCriteria[...]` | `CampaignRepositoryInterface::getList`    |
| GET    | `/V1/ordo/campaigns/:entityId`           | `CampaignRepositoryInterface::getById`    |
| POST   | `/V1/ordo/campaigns`                     | `CampaignRepositoryInterface::save`       |
| PUT    | `/V1/ordo/campaigns/:entityId`           | `CampaignRepositoryInterface::save`       |
| DELETE | `/V1/ordo/campaigns/:entityId`           | `CampaignRepositoryInterface::deleteById` |

```http
POST /rest/V1/ordo/campaigns
{"campaign": {"name": "API Test Campaign", "enabled": true}}

→ 200 {"entity_id":10,"name":"API Test Campaign","enabled":true}
```

A campaign's trigger event (s) are no longer a field on the campaign itself — see
"Campaign triggers" below. A campaign with no trigger rows never fires; add at least one.

### Sparse fieldsets (`fields`)

Every `getList`/read endpoint in this module supports Magento's standard `fields` query param
(`Magento\Framework\Webapi\Rest\Response\FieldsFilter`) to trim the response down to only the
fields you need — same bracket/comma dot-notation Magento's own core APIs use:

```http
GET /rest/V1/ordo/campaigns?fields=items[entity_id,name]
→ 200 {"items":[{"entity_id":10,"name":"Win-back"},{"entity_id":11,"name":"VIP welcome"}]}
```

A single `getById`-style response (no `items` wrapper) is filtered the same way — omit the
`items[...]` wrapper and list the top-level fields directly, e.g.
`?fields=entity_id,name`. An invalid or unrecognized field name is silently dropped, not an
error — the same behavior Magento core's own `fields` filter has everywhere else it's wired up.

## Campaign triggers

The event (s) that start a campaign — a campaign can have more than one (e.g. both
`customer_registered` and `tag_added` running the same conditions/actions chain), so this is its
own flat resource, same shape and convention as conditions/actions below. ACL resource:
`Ordo_Automation::campaigns` (admin token).

| Method | Path                                             | Service method                                   |
|--------|--------------------------------------------------|--------------------------------------------------|
| GET    | `/V1/ordo/campaign-triggers?searchCriteria[...]` | `CampaignTriggerRepositoryInterface::getList`    |
| GET    | `/V1/ordo/campaign-triggers/:entityId`           | `CampaignTriggerRepositoryInterface::getById`    |
| POST   | `/V1/ordo/campaign-triggers`                     | `CampaignTriggerRepositoryInterface::save`       |
| PUT    | `/V1/ordo/campaign-triggers/:entityId`           | `CampaignTriggerRepositoryInterface::save`       |
| DELETE | `/V1/ordo/campaign-triggers/:entityId`           | `CampaignTriggerRepositoryInterface::deleteById` |

```http
POST /rest/V1/ordo/campaign-triggers
{"trigger": {"campaign_id": 10, "trigger_event": "order_placed"}}

→ 200 {"entity_id":3,"campaign_id":10,"trigger_event":"order_placed"}
```

`trigger_event` is one of `order_placed`, `customer_registered`, `tag_added`, `cart_abandoned`
(`Api\Data\CampaignTriggerInterface::TRIGGER_*` constants). A `(campaign_id, trigger_event)` pair
is unique — posting the same pair twice for one campaign is a duplicate, not a second trigger.

## Campaign conditions / actions

Full CRUD on the per-campaign rule rows the admin form's dynamicRows sections edit — a headless
client can now author these too, not just create/enable/disable the parent campaign. Flat
resources, not nested under `/campaigns/:id/...` — filter by `campaign_id` via `searchCriteria`
to get everything on one campaign, the same convention Magento's own APIs use (e.g. order
items). ACL resource: `Ordo_Automation::campaigns` (admin token).

| Method                    | Path                                               | Service method                                     |
|---------------------------|----------------------------------------------------|----------------------------------------------------|
| GET                       | `/V1/ordo/campaign-conditions?searchCriteria[...]` | `CampaignConditionRepositoryInterface::getList`    |
| GET                       | `/V1/ordo/campaign-conditions/:entityId`           | `CampaignConditionRepositoryInterface::getById`    |
| POST                      | `/V1/ordo/campaign-conditions`                     | `CampaignConditionRepositoryInterface::save`       |
| PUT                       | `/V1/ordo/campaign-conditions/:entityId`           | `CampaignConditionRepositoryInterface::save`       |
| DELETE                    | `/V1/ordo/campaign-conditions/:entityId`           | `CampaignConditionRepositoryInterface::deleteById` |
| GET / POST / PUT / DELETE | `/V1/ordo/campaign-actions[/...]`                  | `CampaignActionRepositoryInterface` (same shape)   |

```http
POST /rest/V1/ordo/campaign-conditions
{"condition": {"campaign_id": 12, "type": "order_total_gte", "params_json": "{\"amount\":\"500\"}", "sort_order": 0}}

→ 200 {"entity_id":8,"campaign_id":12,"type":"order_total_gte","params_json":"{\"amount\":\"500\"}","sort_order":0}

GET /rest/V1/ordo/campaign-conditions?searchCriteria[filterGroups][0][filters][0][field]=campaign_id
                                      &searchCriteria[filterGroups][0][filters][0][value]=12
→ 200 {"items":[{"entity_id":8,"campaign_id":12, ...}], "total_count":1}
```

`type` must match a type key registered in `Model\Campaign\ConditionPool` / `ActionPool` (the
same registry the admin form's type dropdown reads from) — an unregistered type won't error on
save, but the dispatcher will log and skip it at trigger time (fails closed, see
`CampaignDispatcher`). `params_json` is the field name (not `params`, the raw DB column) so it
can't collide with the model's own `getParams(): array` decoded-helper method — see
`Api\Data\CampaignConditionInterface` for why.

## Offers

Full CRUD plus one customer-facing action. ACL resource: `Ordo_Automation::config` for CRUD (admin token); `self` for
self-extend (customer token, any authenticated customer — ownership
of the specific offer is checked inside the service, not by the route).

| Method | Path                                   | Service method                         | Auth     |
|--------|----------------------------------------|----------------------------------------|----------|
| GET    | `/V1/ordo/offers?searchCriteria[...]`  | `OfferRepositoryInterface::getList`    | admin    |
| GET    | `/V1/ordo/offers/:entityId`            | `OfferRepositoryInterface::getById`    | admin    |
| POST   | `/V1/ordo/offers`                      | `OfferRepositoryInterface::save`       | admin    |
| PUT    | `/V1/ordo/offers/:entityId`            | `OfferRepositoryInterface::save`       | admin    |
| DELETE | `/V1/ordo/offers/:entityId`            | `OfferRepositoryInterface::deleteById` | admin    |
| POST   | `/V1/ordo/offers/:offerId/self-extend` | `OfferManagementInterface::selfExtend` | customer |

```http
POST /rest/V1/ordo/offers/2/self-extend      (customer token)
→ 200 {"entity_id":2,"customer_id":1,"reference":"API-OFR-1","status":"sent","total":100,
       "currency_code":"PLN","expires_at":"2027-01-07 00:00:00","extension_count":1, ...}

POST /rest/V1/ordo/offers/2/self-extend      (called again — already at the configured max)
→ 400 {"message":"This offer has already been extended the maximum of %1 time(s).","parameters":[1]}

POST /rest/V1/ordo/offers/999999/self-extend (offer doesn't exist, or belongs to someone else)
→ 404 {"message":"Offer with id \"%1\" does not exist.","parameters":[999999]}
```

The 404 response is deliberately identical whether the offer doesn't exist or belongs to a
different customer — see `Model/OfferManagement::selfExtend()` — so the API never confirms
"offer #123 exists, you just don't own it."

`status` is one of `draft`, `sent`, `accepted`, `rejected`, `expired`
(`Api\Data\OfferInterface::STATUS_*`). Self-extension policy (how many times, how many days
each time) is admin-configurable: `Stores → Configuration → Ordo Automation → Offer` /
`Helper\Config::getOfferMaxSelfExtensions()` / `getOfferSelfExtensionDays()`.

## Reorder cycles

Read-only — these rows are computed nightly by `Cron\CalculateReorderCycle`, never written
through the API. ACL resource: `Ordo_Automation::config` (admin token).

| Method | Path                                          | Service method                             |
|--------|-----------------------------------------------|--------------------------------------------|
| GET    | `/V1/ordo/reorder-cycles?searchCriteria[...]` | `ReorderCycleRepositoryInterface::getList` |
| GET    | `/V1/ordo/reorder-cycles/:entityId`           | `ReorderCycleRepositoryInterface::getById` |

```http
GET /rest/V1/ordo/reorder-cycles/1
→ 200 {"entity_id":1,"customer_id":1,"sku":"ordo-test-sku","avg_interval_days":30,
       "last_order_date":"2026-08-25","next_expected_date":"2026-08-28",
       "orders_considered":3,"updated_at":"2026-08-26 12:50:37"}
```

A headless storefront can use this to show "you're due to reorder SKU X" without needing the
admin diagnostic grid at all.

## Segments

Read-only (docs/adr/0108) — segments and their conditions are built in the admin. Membership is
computed live from the segment's conditions, the same way a campaign's `in_segment` condition
sees it, and a disabled segment has no members. ACL resource: `Ordo_Automation::segments`.

| Method | Path                                        | Service method                                |
|--------|---------------------------------------------|-----------------------------------------------|
| GET    | `/V1/ordo/segments?searchCriteria[...]`     | `SegmentRepositoryInterface::getList`         |
| GET    | `/V1/ordo/segments/:segmentId`              | `SegmentRepositoryInterface::getById`         |
| GET    | `/V1/ordo/segments/:segmentId/customers`    | `SegmentMembershipInterface::getCustomerIds`  |
| GET    | `/V1/ordo/customers/:customerId/segments`   | `SegmentMembershipInterface::getSegmentIds`   |

```http
GET /rest/V1/ordo/segments/41
→ 200 {"entity_id":41,"name":"General group","enabled":true,
       "created_at":"2026-12-18 13:23:08","updated_at":"2026-12-18 13:23:08"}

GET /rest/V1/ordo/segments/41/customers
→ 200 [4,13,20,21,45]

GET /rest/V1/ordo/customers/171/segments
→ 200 [41]
```

`/customers` on a large segment returns every member in one response, the same as
`/tags/:tag/customers`.

## Message log

Read-only (docs/adr/0108) — one row per outbound message (email, SMS, WhatsApp, push), written
by the senders. Filter by `customer_id`, `campaign_id`, `channel`, `status` or `sent_at`.
ACL resource: `Ordo_Automation::message_log`.

| Method | Path                                       | Service method                          |
|--------|--------------------------------------------|-----------------------------------------|
| GET    | `/V1/ordo/message-log?searchCriteria[...]` | `MessageLogRepositoryInterface::getList` |

```http
GET /rest/V1/ordo/message-log?searchCriteria[filterGroups][0][filters][0][field]=customer_id
    &searchCriteria[filterGroups][0][filters][0][value]=171&searchCriteria[pageSize]=1
→ 200 {"items":[{"entity_id":14,"channel":"email","customer_id":171,
       "to_address":"customer@example.com","status":"failed",
       "sent_at":"2026-12-15 20:16:07","updated_at":"2026-12-15 20:16:07"}],
       "search_criteria":{...},"total_count":9}
```

## Customer tags

The segmentation primitive campaigns target ("send to everyone tagged `vip`"). ACL resource:
`Ordo_Automation::campaigns` (admin token) — tagging is currently an admin/system action, not
customer self-service.

| Method | Path                                       | Service method                                          |
|--------|--------------------------------------------|---------------------------------------------------------|
| GET    | `/V1/ordo/customers/:customerId/tags`      | `CustomerTagManagementInterface::getTags`               |
| PUT    | `/V1/ordo/customers/:customerId/tags/:tag` | `CustomerTagManagementInterface::addTag`                |
| DELETE | `/V1/ordo/customers/:customerId/tags/:tag` | `CustomerTagManagementInterface::removeTag`             |
| GET    | `/V1/ordo/customers/:customerId/tags/:tag` | `CustomerTagManagementInterface::hasTag`                |
| GET    | `/V1/ordo/tags/:tag/customers`             | `CustomerTagManagementInterface::getCustomerIdsWithTag` |

```http
PUT  /rest/V1/ordo/customers/1/tags/vip           → 200 []
GET  /rest/V1/ordo/customers/1/tags               → 200 ["vip", "engine_e2e_test", ...]
GET  /rest/V1/ordo/customers/1/tags/vip            → 200 true
GET  /rest/V1/ordo/tags/vip/customers              → 200 [1]
DELETE /rest/V1/ordo/customers/1/tags/vip          → 200 []
```

Adding a tag that already exists is a no-op (idempotent); it does **not** re-fire the
`ordo_customer_tag_added` event or re-trigger `tag_added` campaigns a second time — see
`Model/CustomerTagManager::addTag()`.

## Order approvals

Read + a dedicated link-lookup (both admin-scoped) plus two anonymous, token-authenticated
decision endpoints.

| Method | Path                                                | Service method                                           | Auth      |
|--------|-----------------------------------------------------|----------------------------------------------------------|-----------|
| GET    | `/V1/ordo/order-approvals?searchCriteria[...]`      | `OrderApprovalRepositoryInterface::getList`              | admin     |
| GET    | `/V1/ordo/order-approvals/:entityId`                | `OrderApprovalRepositoryInterface::getById`              | admin     |
| GET    | `/V1/ordo/order-approvals/:entityId/decision-links` | `OrderApprovalManagementInterface::getDecisionLinksById` | admin     |
| POST   | `/V1/ordo/order-approvals/:token/approve`           | `OrderApprovalManagementInterface::approveByToken`       | anonymous |
| POST   | `/V1/ordo/order-approvals/:token/reject`            | `OrderApprovalManagementInterface::rejectByToken`        | anonymous |

Both anonymous decision endpoints are rate-limited (`Model\Approval\ApprovalRateLimiter`): 10
attempts per token+IP pair per 15-minute window, checked before the token is even looked up. A
rate-limited call gets `HTTP 429` with `{"message": "Too many attempts. Please wait a while and
try again."}`. Shared with the equivalent email-link controllers
(`Controller\Approval\{Approve,Reject}`, reached via the URLs `decision-links` returns) — one
counter per token+IP regardless of which channel is used to attempt it.

Rejecting an order that is already paid gets `HTTP 400` and changes nothing: the order has to be
refunded or handled in the admin, and the token stays usable.

```http
GET /rest/V1/ordo/order-approvals?searchCriteria[pageSize]=3   (admin token)
→ 200 {"items":[{"entity_id":4,"order_id":8,"admin_email":"admin-approver@example.com",
       "status":"approved","reminders_sent":0,"created_at":"...","decided_at":"...",
       "pending":false}], ...}

GET /rest/V1/ordo/order-approvals/10/decision-links   (admin token)
→ 200 {"approve_url":"http://.../ordo/approval/approve/token/decision-links-test-token",
       "reject_url":"http://.../ordo/approval/reject/token/decision-links-test-token"}

POST /rest/V1/ordo/order-approvals/<token>/approve   (no Authorization header)
→ 200 {"entity_id":5,"order_id":5,"admin_email":"...","status":"approved", ...}

POST /rest/V1/ordo/order-approvals/<same token again>/approve
→ 404 {"message":"Invalid or already-used approval token."}
```

Note what's **not** in the plain `getById`/`getList` response: the `token` field itself is
deliberately excluded from `Api\Data\OrderApprovalInterface` — it never round-trips through the
general read API, so knowing an approval's `entity_id` never lets you reconstruct or guess its
token. The only place the token is ever exposed over the API is baked into the two URLs
returned by `decision-links` — a separate, explicit, admin-ACL-protected action. This closes
what used to be a real limitation: an admin who never saw the original email (e.g. building a
sales-rep mobile app) previously had no way to act on a pending approval at all; now they can
look up the entity_id via `getList`/`getById` and fetch its decision links the same way. There
is still intentionally no way to *create* an approval or retrieve a token for one that's
already been decided — the token is only ever minted once, by `Observer\HoldOrderForApproval`.

## Free gift above threshold

Cascading cart-subtotal tiers per offer: every tier whose `min_subtotal` the cart has reached
ADDS `gift_slots` to the customer's earned total — cumulative across tiers, and across every
active offer, not a single flat threshold. Admin manages offers/tiers/gift-pool SKUs (`Ordo_Automation::free_gifts`);
any authenticated customer reads
eligibility and picks gifts for their own cart, and a guest does the same with the masked cart id
(the one `POST /V1/guest-carts` returns), without a token.

| Method              | Path                                                 | Service method                                     | Auth     |
|---------------------|------------------------------------------------------|----------------------------------------------------|----------|
| GET                 | `/V1/ordo/free-gift-offers?searchCriteria[...]`      | `FreeGiftOfferRepositoryInterface::getList`        | admin    |
| GET/POST/PUT/DELETE | `/V1/ordo/free-gift-offers[/:entityId]`              | `FreeGiftOfferRepositoryInterface::*`              | admin    |
| GET/POST/PUT/DELETE | `/V1/ordo/free-gift-offer-tiers[/:entityId]`         | `FreeGiftOfferTierRepositoryInterface::*`          | admin    |
| GET/POST/PUT/DELETE | `/V1/ordo/free-gift-offer-products[/:entityId]`      | `FreeGiftOfferProductRepositoryInterface::*`       | admin    |
| GET                 | `/V1/ordo/carts/:cartId/free-gift-eligibility`       | `FreeGiftManagementInterface::getEligibility`      | customer |
| PUT                 | `/V1/ordo/carts/:cartId/free-gifts`                  | `FreeGiftManagementInterface::selectGifts`         | customer |
| GET                 | `/V1/ordo/guest-carts/:cartId/free-gift-eligibility` | `GuestFreeGiftManagementInterface::getEligibility` | guest    |
| PUT                 | `/V1/ordo/guest-carts/:cartId/free-gifts`            | `GuestFreeGiftManagementInterface::selectGifts`    | guest    |

Tiers and gift-pool SKUs are flat resources filterable by `offer_id` via `searchCriteria`, same
pattern as campaign conditions/actions — not nested under `/free-gift-offers/:id/...`.

```http
POST /rest/V1/ordo/free-gift-offers          (admin token)
{"offer": {"name": "Spend more, get more", "enabled": true}}
→ 200 {"entity_id":1,"name":"Spend more, get more","enabled":true, ...}

POST /rest/V1/ordo/free-gift-offer-tiers     (admin token)
{"tier": {"offer_id": 1, "min_subtotal": 100, "gift_slots": 1}}
{"tier": {"offer_id": 1, "min_subtotal": 300, "gift_slots": 1}}
→ each tier ADDS to the total earned — a 300 subtotal earns 1 + 1 = 2 gift slots for this offer,
  not just the top tier's 1.

POST /rest/V1/ordo/free-gift-offer-products  (admin token)
{"product": {"offer_id": 1, "sku": "GIFT-MUG"}}
{"product": {"offer_id": 1, "sku": "GIFT-TOTE"}}

GET /rest/V1/ordo/carts/7/free-gift-eligibility   (customer token, cart subtotal = 300)
→ 200 {"earned_slots":2,"used_slots":0,"remaining_slots":2,"eligible_skus":["GIFT-MUG","GIFT-TOTE"]}

PUT /rest/V1/ordo/carts/7/free-gifts         (customer token)
{"selection": {"skus": ["GIFT-MUG", "GIFT-TOTE"]}}
→ 200 {"earned_slots":2,"used_slots":2,"remaining_slots":0,"eligible_skus":[...]}
  Adds each SKU to the cart as a quote item with custom_price 0; replaces any previously
  selected gifts on that cart (idempotent — call again with a different list to change the
  selection). Requesting more SKUs than remaining_slots, or a SKU outside the pool, is rejected
  before anything is added.
  A gift is always its own cart line with quantity 1, also when the same product is already in the
  cart as a paid one.
```

The request body wraps `skus` in a `selection` object (`Api\Data\FreeGiftSelectionInterface`)
rather than passing a bare array as the second parameter — Magento's WebAPI path-param
overrider (`ParamsOverrider::overrideRequestBodyIdWithPathParam`) crashes with
`ReflectionException: Class "string[]" does not exist` on a route that combines a path
parameter with a body that is a single top-level key mapping to a scalar array (found by
actually calling the endpoint against a live instance — see `Test/Api/README.md`). A real data
object sidesteps it.

```http

PUT /rest/V1/ordo/carts/999/free-gifts       (cart belongs to a different customer)
→ 404 {"message":"Cart with id \"999\" does not exist."}
```

If the cart subtotal later drops below what earned the current selection (e.g. the customer
removes a paid item), `Observer\TrimExcessFreeGifts` silently drops the excess gifts on the next
totals recalculation — the customer keeps whatever still fits their earned slots. A master
on/off switch lives at `Stores → Configuration → Ordo Automation → Free Gift Above Threshold`
(`Helper\Config::isFreeGiftEnabled()`); individual offers also have their own `enabled` flag.

## Credit limit status

Previously cron/email-only (`Cron\SendCreditLimitAlerts`) with nothing a headless storefront
could query to show "how much credit do I have left" in a customer's account. `mine` resolves
the customer straight from the token — no id needed, and nothing to enumerate.

| Method | Path                                          | Service method                                         | Auth     |
|--------|-----------------------------------------------|--------------------------------------------------------|----------|
| GET    | `/V1/ordo/credit-limit/mine`                  | `CreditLimitManagementInterface::getMyStatus`          | customer |
| GET    | `/V1/ordo/customers/:customerId/credit-limit` | `CreditLimitManagementInterface::getStatusForCustomer` | admin    |

```http
GET /rest/V1/ordo/credit-limit/mine   (customer token)
→ 200 {"credit_limit":1000,"used_credit":300,"available_credit":700,"utilization_percent":30}

GET /rest/V1/ordo/credit-limit/mine   (customer with no credit_limit attribute set)
→ 200 {"credit_limit":0,"used_credit":0,"available_credit":0,"utilization_percent":0}

GET /rest/V1/ordo/customers/12/credit-limit   (admin token, customer over their limit)
→ 200 {"credit_limit":500,"used_credit":750,"available_credit":-250,"utilization_percent":150}
```

`available_credit` is deliberately **not clamped to zero** — a negative value means the
customer is already over their limit by that amount, which is meaningfully different from "0
left, but still within limit" and a UI may want to render the two differently.
`used_credit` is computed live from `SUM(sales_order.total_due)` across the customer's
non-canceled orders (`Model\CreditLimitCalculator::getUsedCredit()`), not a cached counter, so
this always reflects the current state, not the value at the last alert cron run.

## AI-agent quote

Third and final step of AI-agent commerce readiness (GEO), after the `ai_agent` product feed
(`/ordo/productfeed/aiagent`) and the `/.well-known/ai-plugin.json` discovery manifest. Prices
a basket of SKUs+quantities for a given shipping destination in one call — the same
"assemble already-existing calculators into one response" shape as the other endpoints on this
page, except here the underlying calculator is a real, throwaway `Magento\Quote\Model\Quote`
(never persisted) run through Magento's own price/discount/tax/shipping engines.

| Method | Path                     | Service method                          | Auth      |
|--------|--------------------------|------------------------------------------|-----------|
| POST   | `/V1/ordo/ai-agent/quote` | `AiAgentQuoteManagementInterface::getQuote` | anonymous |

`anonymous` here doesn't mean unauthenticated — Magento's ACL layer does nothing for this route
on purpose, since an AI agent has no Magento customer/admin session. The real credential is an
API key, checked (and rate-limited) by `Plugin\AiAgent\AuthenticateQuoteRequestPlugin` before the
service method ever runs:

```http
POST /rest/V1/ordo/ai-agent/quote
Authorization: Bearer oaa_<the plaintext key from "bin/magento ordo:ai-agent:api-key:generate">
Content-Type: application/json

{
  "items": [{"sku": "24-MB01", "qty": 2}, {"sku": "MISSING-SKU", "qty": 1}],
  "countryId": "US",
  "postcode": "10001"
}

→ 200 {
  "currency": "USD",
  "subtotal": 60,
  "discount_amount": 0,
  "shipping_amount": 5,
  "grand_total": 65,
  "estimated_delivery_days": 5,
  "lines": [{"sku": "24-MB01", "qty": 2, "unit_price": 30, "row_total": 60}],
  "unmatched_skus": ["MISSING-SKU"]
}
```

- A SKU that doesn't match any product is **skipped, not a request failure** — reported back in
  `unmatched_skus` instead. The request only fails (`400`) if *none* of the requested SKUs
  matched anything.
- `shipping_amount` is the cheapest of whatever carriers/methods are configured for the given
  `countryId`/`postcode`/`region` — the same rate a real checkout would quote.
- `estimated_delivery_days` is a flat, store-wide config value (Stores > Configuration > Ordo
  Automation > AI-Agent Commerce Readiness), not a per-order calculation — this module has no
  real per-carrier/per-route logistics data.
- Missing/invalid `Authorization` header → `401`. Over the configured per-key requests/minute
  budget → `429`. Feature disabled (master `ai_agent` toggle) → `404`.

Keys are issued/revoked via `bin/magento ordo:ai-agent:api-key:generate|revoke|list` — there is
no admin grid for them; see `Model/AiAgent/AiAgentApiKeyStore`'s own doc for why.

## Full example: campaign CRUD round trip

```bash
TOKEN=$(curl -s -X POST "$BASE/rest/V1/integration/admin/token" \
  -H 'Content-Type: application/json' \
  -d '{"username":"admin","password":"..."}' | tr -d '"')

curl -s -X POST "$BASE/rest/V1/ordo/campaigns" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"campaign":{"name":"Win-back","enabled":true}}'
# → note the returned entity_id, then give it a trigger:

curl -s -X POST "$BASE/rest/V1/ordo/campaign-triggers" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"trigger":{"campaign_id":<id>,"trigger_event":"cart_abandoned"}}'

curl -s "$BASE/rest/V1/ordo/campaigns?searchCriteria[pageSize]=10" \
  -H "Authorization: Bearer $TOKEN"

curl -s -X DELETE "$BASE/rest/V1/ordo/campaigns/<id>" -H "Authorization: Bearer $TOKEN"
```

## GraphQL (headless/PWA storefront)

Every customer-facing storefront touchpoint above this line is REST; the ones below are
GraphQL instead — `Controller\Track\*`/`Controller\Offer\*`'s plain frontend controllers have no
GraphQL-native equivalent for a decoupled/PWA Studio storefront to call (see `ROADMAP.md`'s
"GraphQL storefront API" section for the full phased plan — all three phases below are shipped).
Covered by `Test/GraphQl/` (see `Test/GraphQl/README.md`).

Identity: a logged-in customer comes from the same customer token REST already issues
(`POST /rest/V1/integration/customer/token`), sent as the usual `Authorization: Bearer <token>`
header — GraphQL resolves it via `ContextInterface::getUserId()`, not a session. `visitorId` is
always an explicit argument (tracker.js's own `ordo_visitor_id` cookie value), same as
`Controller\Track\Poll`'s existing param-based fallback.

| Field | Kind | Mirrors |
|---|---|---|
| `ordoTrackerPoll(visitorId: String)` | Query | `GET /ordo/track/poll` |
| `trackOrdoEvent(eventType, eventKey, visitorId)` | Mutation | `POST /ordo/track/event` |
| `dismissOrdoNotification(notificationId, visitorId)` | Mutation | `POST /ordo/track/dismiss-notification` |
| `submitOrdoSurveyResponse(surveyId, score, visitorId)` | Mutation | `POST /ordo/track/submit-survey-response` |
| `ordoOffers` | Query | `Controller\Offer\Index` ("My Offers" page) — requires a logged-in customer, `[]` for a guest |
| `extendOrdoOffer(offerId: Int!)` | Mutation | `POST /V1/ordo/offers/:offerId/self-extend` |
| `ordoCreditLimit` | Query | `GET /V1/ordo/credit-limit/mine` — requires a logged-in customer (GraphQL authorization error for a guest, not `null`) |
| `registerOrdoPriceWatch(productId, watchType, visitorId, email)` | Mutation | `Controller\Track\RegisterPriceWatch` |
| `unregisterOrdoPriceWatch(productId, watchType, visitorId)` | Mutation | no REST equivalent — first customer-facing transport for `PriceWatchSubscriptionManager::unregister()` |
| `registerOrdoPushSubscription(endpoint, p256dh, auth, visitorId)` | Mutation | `POST /ordo/track/register-push-subscription` |
| `unregisterOrdoPushSubscription(endpoint, visitorId)` | Mutation | `POST /ordo/track/unregister-push-subscription` |
| `ordoReferralCode` | Query | `GET /ordo/referral/myCode` — the customer's referral code and share link; `ok: false, reason: "referral_disabled"` when the program is off. Requires a logged-in customer |
| `ordoGoogleWalletPass` | Query | `GET /V1/ordo/loyalty-wallet-pass/google` — the "Save to Google Wallet" link; `ok: false` with the reason when off or not configured. Requires a logged-in customer |

```bash
curl -s -X POST "$BASE/graphql" -H 'Content-Type: application/json' -d '{
  "query": "mutation($v: String!) { trackOrdoEvent(eventType: \"product_view\", eventKey: \"24-MB01\", visitorId: $v) { ok reason } }",
  "variables": {"v": "a-real-visitor-id"}
}'

curl -s -X POST "$BASE/graphql" -H 'Content-Type: application/json' -d '{
  "query": "query($v: String) { ordoTrackerPoll(visitorId: $v) { popup { headline body cta_label cta_url } notifications { id headline } survey { id question } } }",
  "variables": {"v": "a-real-visitor-id"}
}'

curl -s -X POST "$BASE/graphql" -H 'Content-Type: application/json' -H "Authorization: Bearer $CUSTOMER_TOKEN" -d '{
  "query": "{ ordoOffers { entity_id reference status total currency_code expires_at can_self_extend self_extension_days } ordoCreditLimit { credit_limit used_credit available_credit utilization_percent } }"
}'

curl -s -X POST "$BASE/graphql" -H 'Content-Type: application/json' -H "Authorization: Bearer $CUSTOMER_TOKEN" -d '{
  "query": "mutation { extendOrdoOffer(offerId: 123) { ok reason offer { expires_at } } }"
}'

curl -s -X POST "$BASE/graphql" -H 'Content-Type: application/json' -H "Authorization: Bearer $CUSTOMER_TOKEN" -d '{
  "query": "{ ordoReferralCode { ok reason code shareUrl } ordoGoogleWalletPass { ok reason saveUrl } }"
}'
# → {"data":{"ordoReferralCode":{"ok":true,"reason":null,"code":"MIZ28FDP",
#    "shareUrl":"https://shop.example/ordo/referral/track/?ref=MIZ28FDP"},
#    "ordoGoogleWalletPass":{"ok":false,"reason":"Loyalty wallet pass is not enabled.","saveUrl":null}}}

curl -s -X POST "$BASE/graphql" -H 'Content-Type: application/json' -d '{
  "query": "mutation($v: String!) { registerOrdoPriceWatch(productId: 123, watchType: \"price_drop\", visitorId: $v) { ok reason } }",
  "variables": {"v": "a-real-visitor-id"}
}'

curl -s -X POST "$BASE/graphql" -H 'Content-Type: application/json' -d '{
  "query": "mutation($v: String!) { registerOrdoPushSubscription(endpoint: \"https://fcm.googleapis.com/fcm/send/...\", p256dh: \"...\", auth: \"...\", visitorId: $v) { ok reason } }",
  "variables": {"v": "a-real-visitor-id"}
}'
```
