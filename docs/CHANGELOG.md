# Changelog

All notable changes to this module are documented here. Format loosely
follows [Keep a Changelog](https://keepachangelog.com/).

`ordo-site/changelog.html` (separate repo, deployed to ordo.marketing) gets a short,
plain-language entry for every tagged version automatically (see `.github/workflows/release.yml`) —
no manual step needed here anymore.

Unreleased changes are not written here: each PR adds its own file under `changelog.d/` (see
`changelog.d/README.md`), and `scripts/changelog-assemble.sh` turns them into a dated section at
release time. `## [Unreleased]` below stays empty.

## [Unreleased]

## [1.27.1] - 2026-12-31

### Changed

- Updated the bundled Drawflow library, which draws the campaign Flow editor, from 0.0.59 to 0.0.60.
- Revenue analytics: the "New Customer" filter is about ten times faster on a big store (0.3 s instead of 3 s with 500,000 orders).
- A campaign sent to a whole segment goes out through the queue, without a break after every 1,000 customers. Before, 1,000 customers were reached every 5 minutes at most. If your server starts queue consumers from a list of its own, it has to include `ordo.automation.campaign.dispatch_bulk`.

### Fixed

- The tag "reorder_cycle_at_risk" is taken off a customer whose expected order is overdue by more than the number of days after which reminders stop (30 by default). Before, a customer who stopped buying a product kept the tag for good and came back in every weekly email to the sales rep.
- The "Send GA4 event" action no longer reports all guest orders as one and the same person in Google Analytics; every guest order has its own ID now.
- A free gift is still treated as a gift after a guest logs in to an account that already has a cart. Before, it became an ordinary product for 0 that stayed in the cart even after the paid products were taken out.
- An order placed without an account no longer writes an error to the log for every campaign action that needs an account, such as an SMS or a popup. These actions still do nothing for a guest.
- A price alert set by a guest follows the store view it was set on: its price, its on/off setting and its email. Before, the default store view decided, so a guest of a second website heard about prices of the first one.
- A campaign popup that the customer has not seen within 30 days is discarded. Before, it waited forever, so an old offer could show up a year later. The number of days is a new setting (0 = no limit).

## [1.27.0] - 2026-12-24

### Added

- Order campaigns can also run for orders placed without an account (off by default). A guest gets marketing email only when subscribed to the newsletter, and each email has its own unsubscribe link.
- Campaign condition "Order of a guest or a customer": run a campaign only for orders placed without an account, or only for customers.

### Fixed

- The SMS for a cart whose reminder email was not opened is in the language of the store view, shows the amount with its currency and has a link that brings the cart back. Before, it was always in English, with a bare number such as "150.0000" and no link.
- The cart rule "cheapest item free" now takes off the whole price including tax when the shop applies discounts to prices with tax. Before, the customer still paid the tax of the free item.
- A coupon that is valid for a shorter time than "Remind this many days before a coupon expires" gets its reminder after half of its time. Before, a 2-day coupon was reminded about within an hour of the customer getting it.
- Customers without a store view, such as those from a Magento customer import that names no store, count as customers of the default store view of their website. Before, reminders and campaigns with settings that differ between store views skipped them, and their emails used the default settings instead of those of their website.
- Email opens, clicks and returned messages are now counted in shops with a domain longer than 24 characters. The message id did not fit in the database there, so the numbers stayed at 0 and the abandoned cart SMS went out even to customers who had opened the email.
- The GDPR / Consent and Customer 360 pages find customers of every website. Before, with separate customer accounts per website, only those of the default one were found, so the data of the others could not be exported or erased. When an email has several accounts, the page asks which one to open.
- A customer whose order waits for approval now sees it in "My Orders" with the status "Pending Approval". Before, the order was missing there and the link to it led back to the list.
- "Cheapest item free" gives one free unit when the same product is on several lines of the cart, for example a mug with two different engravings. Before, one unit on every such line was free.
- Loyalty points and referral rewards for an order placed in the admin now follow the settings of the store the order belongs to. Before, the default settings were used, so the customer got no points or the wrong number.
- Switching on reorder reminders no longer emails customers about products they stopped buying long ago. A new setting skips orders that became due more than 30 days ago (0 = no limit), as the other reminders already do.
- "Save Campaign" and "Save & Continue Edit" now also save changes made on the campaign canvas. They reported success and dropped them.
- In a shop with a separate storefront, customers who sign up get the welcome email, "Customer Registered" campaigns and a sales rep. Before, this worked only on Magento's own sign-up page. Accounts created by another system or by an admin still get none of these. If your own code already sends Magento's `customer_register_success` event for such sign-ups, remove it, or customers get two welcome emails.
- Installing Ordo no longer breaks Magento's SOAP API and the REST schema (`/rest/all/schema`): both answered with an error for every service of the shop, not only for Ordo's.
- Survey and NPS answers are no longer deleted after a day. Segments and campaign conditions such as "NPS score at least" stopped matching the next night, and Customer 360 said the customer was never surveyed. The latest answer to each question now stays.
- On-site tracking, popups, surveys, browser notifications and price watches work in a shop installed in a subfolder, and with store codes in the address they use the settings of the store view the visitor is on. Before, requests went to a fixed address: in a subfolder nothing worked, and with store codes the default store view answered.
- A free gift the customer no longer qualifies for, for example after the offer ended, now always leaves the cart. It could stay as an ordinary product for 0 and be ordered.

## [1.26.0] - 2026-12-24

### Added

- New action "Change the customer group": move everyone in a segment to another customer group at once, or let a campaign do it, for example after a customer spends enough. On the segment page it is offered only to admins who may manage customers.
- Choose which payment methods use the credit limit (Stores → Configuration → Ordo Automation → Credit Limit Alert), for example only bank transfer. Orders paid another way, such as by card, then neither use up the limit nor get stopped at checkout. With nothing selected, every method counts, as before.

### Changed

- Plainer texts in the admin: notes in the settings, the campaign timeline, the dashboard and the email step no longer use names from the code. "CLV At Least" is now "Customer Lifetime Value At Least".

### Fixed

- The names of scheduled messages on the dashboard are translated, the Product Performance report shows "18414" purchases instead of "18414.0000", and the Template Test Send page has one heading instead of two.
- Deleting a customer in Magento now also deletes what Ordo kept about them, such as tags, scores, browsing history, messages and the address they were sent to. It happens in the background within about an hour. The results of past campaigns stay. Before, all of it was left behind.
- The Order Approvals list no longer shows an order as "Pending" after it was canceled or moved on in the admin. It now says "No Longer Waiting" and offers no Approve and Reject links, which only ended in an error. An order put on hold is still "Pending".
- The Product Performance report no longer shows a negative "Abandon Rate". It compared all purchases ever made with views counted only since tracking was switched on. It now compares the views and orders of the last 7 days. The two totals next to it are unchanged.
- An email that went out on the second try, after the mail server was busy, had no one-click unsubscribe and its opens, clicks and returns were not counted. It is now the same as an email sent at once.
- "Send test" and "Duplicate" are now on the steps of a saved campaign too. They used to appear only on steps added since the page was opened. A duplicated step now also keeps its split variants and condition groups.
- A segment that a campaign, another segment, an ad audience or a cart price rule still uses can no longer be deleted by accident. The message lists where it is used. Before, those campaigns and discounts silently stopped working for everyone.
- The settings page shows the numbers Ordo really uses. Over 70 fields, such as "Send reminder N minutes after last cart activity", looked empty although a default was in use.

## [1.25.0] - 2026-12-24

### Added

- Joining Magento's newsletter now also allows promotional emails from Ordo, and leaving it stops them. Customers who joined earlier can be included with a button on the GDPR / Consent page. It can be turned off in the Email settings.
- Email opens and clicks can now be counted by the store itself, without SendGrid. Off by default: Stores > Configuration > Ordo Automation > Messaging Channels > Email.
- New Sender Health page: checks whether the domain you send from has the SPF and DMARC records that Gmail and others look for, and how many emails came back in the last 30 days.
- Ordo stops writing to an email address that does not exist, once the mail provider reports it (SendGrid). Emails start again when the customer changes the address. Repeated mail to dead addresses made other messages more likely to land in spam.
- On-site tracking can wait until the visitor accepts cookies, in Magento's own cookie notice or another cookie tool. Off by default: Stores > Configuration > Ordo Automation > Tracking & AI Content > On-Site Behavior Tracking.

### Fixed

- Approvers are no longer reminded about orders that stopped waiting for approval, for example because
  they were canceled in the admin. The dashboard doesn't count them as waiting either.
- In stores with more than one currency, the minimum cart value for abandoned cart and checkout
  reminders and the "Cart Subtotal" condition compare the cart in the store's base currency. They used
  the shopper's currency, so 100 in a weaker currency passed a limit of 100.
- "Erase all data" on the GDPR page asks for confirmation again. The question never showed, so one click
  erased the customer's data for good.
- Erasing a customer's data no longer signs them up again. What the customer opted out of is kept, so
  they stay unsubscribed and their email address isn't sent to ad platforms.
- Messages that failed or never arrived no longer count towards a customer's message limit. A wrong
  phone number could use up the limit and hold back emails that would have arrived.
- Orders placed before the loyalty programme was switched on no longer earn points when they are
  changed later. Shipping, invoicing or even canceling such an order used to give the customer points.
- "Send test" on an email step sends the template picked in that step. It always sent the general
  campaign template, so the test showed a different email than the one customers got.

## [1.24.0] - 2026-12-23

### Added

- **Count customers** on the segment form counts the conditions on the screen, saved or not, including on a
  new segment. The counting runs in the background, so a big store stays fast.
- **Show customers** opens the customer list with only the customers of that segment. The list also has an
  **Ordo Segment** filter of its own.
- Campaigns have a new condition, "Is in a counted segment". It uses the list from the last count of a segment
  instead of checking all of the segment's conditions again for every customer.
- Two new campaign triggers: "Joined a Segment" and "Left a Segment". A campaign starts for each customer whose
  membership changed since the previous count of the segment. A new or edited segment starts nothing the first time.

### Changed

- The score rule, lead routing rule, ad audience, free gift, content block, WhatsApp template and email draft forms have the look of the segment form: labels above the fields and short fields for numbers. Attribute, operator and value are on one line.
- The campaign flow editor looks like the rest of Ordo: white blocks with a colored line for a trigger, condition
  or action, the same fields and buttons as on the segment form, and tidy A/B test variants.
- A saved campaign with several conditions opens with them one below another, so the lines between blocks are no
  longer hidden behind them and more of the campaign fits on the screen.
- The list of campaigns shows the names of triggers ("Order Placed") instead of their codes ("order_placed"), and
  its trigger filter is a list to choose from.
- The campaign flow editor uses the same grouped menu as segments to choose a trigger, condition or action, and
  its conditions have the same names as on the segment form. Saved campaigns don't change.
- A saved segment is counted right away instead of waiting for the hourly run. In the segment list the
  number of customers is now called "Customers", with the time it was counted next to it.
- The free gift offer form uses plain words ("How many gifts", "Gifts to choose from"), is fully translated, and shows under each tier how many gifts a customer gets in total at that amount.
- The descriptions above the lists in the admin are short, written in plain words and translated into all 19 languages. They were in English only, and some named internal parts of the code.
- The main buttons inside Ordo pages (Compare, Import, Send, Apply) use Ordo's violet instead of a mix of violet and orange. Buttons in the page header stay as in the rest of Magento.
- Refunded money no longer counts as customer spend in RFM scores, projected customer value and the customer view. Scores of customers with refunds change at the first nightly recount after the update.
- Bulk actions on a segment open the same kind of menu as its conditions, and there are more of them: remove
  a tag, give loyalty points and assign a sales rep, next to adding a tag and score points. Ordo asks for
  confirmation, with the number of customers, before it runs anything.
- The segment form reads like sentences: "Spent at least 500 in total and has the tag vip". Pick a
  condition from a menu with plain names ("Total spent", "Late with a reorder"), fill it in where it stands, and click a single "and" or "or" to
  switch just that one. Undo takes back the last change. Segments you already have stay as they are.
- Conditions about the order, cart or visitor that started a campaign ("Order Total", "Cart Subtotal",
  "Refund Total", "Visitor Has Tag") are no longer offered for a segment, where they never matched anyone.
- Actions inside an A/B test variant have the same fields as anywhere else in a campaign, instead of a box for
  typing JSON.

### Fixed

- The automatic A/B test winner is chosen from the current test only. After you changed the variants,
  the results of the previous test could decide the new one within an hour. Changing a variant's
  content or weight now starts the count again; saving a campaign without touching them doesn't.
- The A/B test winner "by revenue" compares revenue per sent message. It used to compare the total,
  so the variant with more traffic won.
- The A/B test winner by click-through rate ignores messages that were never sent (failed, held back
  by the frequency cap, or to customers who opted out).
- Canceled orders no longer help an A/B test variant win.
- Browse abandonment, wishlist abandonment and stalled payment reminders follow the settings of each
  store view. Before, the default store view's settings applied to every customer. If your store views
  have different settings, check them before updating: a store where a reminder is on starts sending.
- The import page description and messages on the segment overlap page, the template test page and next to the "Refresh Now" and "Recalculate Now" buttons are now translated. They were always in English.
- `{{customer_first_name}}` in the prompt of the "Generate AI Content" step is now replaced with the
  customer's first name. Before, the AI got the placeholder itself.
- Campaign comparison, revenue analytics, the RFM report, the campaign list and the campaign funnel show amounts as money, for example $1,234.50. Some showed the raw value (1234.5000) and none showed the currency.
- Minimum amounts typed with a comma or with spaces ("500,00", "1 000", "1 000,50") now work. The
  order total, cart subtotal and refund total conditions read them as zero and matched every order,
  and the lifetime total and projected lifetime value conditions matched nobody. An empty order, cart
  or refund minimum still means no minimum; one that isn't a clear number ("abc", "1,000") now
  matches nothing, so check your campaigns if you typed one that way.
- Birthday and anniversary campaigns use the day in the shop's own time zone. In American time zones they could go out
  the evening before.
- Rejecting an order that is already paid no longer does nothing while saying "rejected". The person
  who clicks the link now sees that the order is paid and has to be refunded or handled in the admin,
  and the approval stays open. Ordo never refunds a payment on its own.
- Approving an order that was paid at checkout now gives it the status "Processing" instead of
  "Pending".
- The score rule and lead routing rule forms show a searchable list of customer attributes. Before, there was only a text box, and the attribute code had to be typed from memory.
- "Back in stock" alerts wait until the product is really back. They went out at the next check, up to
  15 minutes after the customer signed up, while the product was still out of stock.
- The bulk actions of a segment have an arrow that shows they can be opened. Closed, the panel looked empty.
- Lines between blocks in the campaign flow editor end at the blocks right after the page opens and when a block
  grows. Before, they pointed beside a block until it was moved.
- Campaign results count each order once. An order placed after several messages used to add its value
  once per message, on the dashboard, in the campaign funnel and in the weekly summary email. Canceled
  orders no longer count there or in the campaign comparison, which also no longer counts the control
  group of a campaign as sent. Expect lower, correct numbers after the update.
- Recommended products and content blocks in campaign emails are built in the customer's own store. Customers
  of every other store got links, prices, currency and product names of the default one.
- Saving a campaign no longer drops the customers who are waiting for one of its delayed steps. Even
  renaming a campaign used to remove all of them without a message. Customers waiting for a step you
  delete are still removed with it.
- A segment blast with a start date Ordo can't read no longer goes out to the whole segment at once. It
  does not start until the date is corrected.
- The campaign editor refuses a start date it can't read and shows the right format. Before, a scheduled
  campaign with such a date was saved and never started. Dates without seconds are accepted.
- The "cheapest item free" cart rule looks only at the products the rule applies to, and prices a configurable product
  correctly. It could give no discount at all, or give away a more expensive product.
- A sold variant of a configurable product counts as one purchase in the Product Performance report and
  the best sellers. It used to count twice. Numbers collected so far are corrected during the update.
- Coupon codes that Ordo generates (campaigns, loyalty points, the prize wheel) now work with a cart
  price rule of type "Specific Coupon" that doesn't have "Use Auto Generation" ticked. The cart used
  to reject these codes as invalid. Existing campaigns need no change; codes already sent for such a
  rule stay invalid.
- With checkout blocking on, an order that uses up the credit limit exactly is now accepted. Only an order that would go over the limit is blocked.
- Total orders and lifetime spend in the Customer 360 view no longer include canceled orders.
- The dashboard counts campaigns for every trigger. It knew only the first six, left the others out, and showed a technical code such as `price_drop` as the trigger of a campaign.
- Amounts in emails now have a currency and normal formatting, for example "€1,234.50" instead of
  "1234.5000": the abandoned cart reminder (the cart's currency), the order approval request and its
  reminder (the order's currency), the credit limit warning and the price drop alert for guests (the
  shop's base currency). Your own versions of these templates improve too, without changes. If you
  typed a currency next to the amount in such a template, remove it so it isn't shown twice.
- When an email, SMS or WhatsApp message failed and its retry fell into quiet hours, the customer
  got the later steps of the campaign twice. Now only the failed message waits and is sent once quiet
  hours end. The same goes for a retry of an email that waits for the best send time.
- A customer can extend only an offer that is still open. Accepted, rejected, expired and draft offers could be
  extended through the API or an old copy of the page, although the button was hidden.
- Choosing a free gift that is out of stock no longer leaves the previous gift in the cart uncounted, which let a
  customer collect more free gifts than the cart had earned.
- Products without an image are left out of the product feeds, as intended. They used to appear with a
  broken image link.
- Product feeds (Google, Meta, AI agents) give the same price as the product page. A shop that keeps prices without
  tax and shows them with tax sent the lower price without tax, which Google and Meta reject as a mismatch.
- Product feeds show the current price of a product, with special prices and catalog price rules. They
  used to show the regular price, so ads could disagree with the store.
- The "Send test" button in the campaign flow editor now sends the test message. It always answered that the send had failed.
- A free gift is always one unit on its own cart line. A customer could raise the gift's quantity in
  the cart and get all of it free, and picking a gift that was already in the cart as a paid product
  made the paid units free too.
- The campaign funnel no longer counts messages that never went out as "Sent": customers who had
  opted out, messages stopped by the frequency cap and failed ones.
- Erasing or exporting a customer's data (GDPR) now covers the referral program. The record of who invited whom,
  with the IP address used at sign-up, was left behind and was missing from the export. When upgrading: repeat the
  erasure for customers erased before this version.
- A headless storefront can send every visitor event over GraphQL. `trackOrdoEvent` refused `exit_intent`,
  `search_no_results`, `utm_source` and `utm_campaign`, so campaigns started by them did not work there.
- Guests can pick a free gift. Two new API addresses, `/V1/ordo/guest-carts/:cartId/free-gift-eligibility` and
  `/V1/ordo/guest-carts/:cartId/free-gifts`, take the guest cart id and need no login. The existing ones
  refused everyone without a customer account.
- Exporting and importing a campaign or segment keeps its websites, and for a segment also the setting that shows it
  to customers. A campaign limited to one website used to reach the customers of all of them after an import. When
  none of the websites exist in the new shop, it is imported switched off. Files exported before this version don't
  name the websites: check them after importing.
- An imported campaign that is enabled starts working at once. It could wait until the cache expired.
- Lead routing rules on built-in customer fields (name, VAT number, date of birth, gender and others)
  now work. "Equals" and "Contains" never matched and "Not Equals" always did, so leads went to the
  wrong sales reps; only group, website, store and email worked. Reps already assigned stay as they
  are.
- Loyalty points expire, and the "points expiring" campaigns run, by the settings of the customer's own
  store view. They used to follow the default store view for everyone. **If your store views have
  different loyalty point expiry settings, check them before updating:** points of customers whose store
  has a shorter period expire on the first run.
- Switching on Loyalty Milestones no longer starts milestone campaigns for the whole customer base at once. The first
  run only tags customers for what they reached before; campaigns start for milestones reached afterwards.
- About 70 texts in the admin panel and the shop that stayed in English in every language are now translated, among them the unsubscribe page, the order approval page, loyalty point messages and the titles of edit pages. The setup guide, the segment overlap page and several field notes are shorter and no longer use technical terms.
- "New Arrivals" product blocks show the newest products first. They showed the oldest products of the
  category or rule.
- An A/B test is no longer decided when nobody clicked or ordered, or when the best variants are equal. It used to end
  for good with the first variant as the winner.
- A customer's NPS score no longer disappears after they answer another survey. The "NPS Score At
  Least" and "NPS Score At Most" conditions and the customer's 360 view looked at the last answer of
  any kind, so one answered text or choice question removed the customer from promoter and detractor
  segments. They now use the customer's latest NPS answer.
- The reminder about an expiring offer writes the amount the way the customer account does, "USD 1,234.50" instead of
  "USD 1234.5", and the message after extending an offer gives the new date without "00:00:00".
- When a customer extends an offer, they now get a new reminder before the new expiry date. Before,
  an offer was reminded about only once, so an extended offer could expire without notice.
- "Order Placed" campaigns run once per order. They ran twice when Magento saved a new order twice
  in a row, for example when an admin edited an order. The same is fixed for "Order Shipped" and
  "Order Refunded".
- A customer's own limit of marketing messages (the Communication Preferences page) now works also in a store
  that has no frequency cap of its own. It was saved but ignored. When upgrading: customers who set a limit
  will get fewer messages from now on.
- Inside a condition group of a segment, "NPS score at most", "Survey response equals", "Event occurred" and "Message
  engaged" have normal fields instead of a box for raw JSON.
- The popup frequency cap also covers popups that were waiting while the customer was away. They used
  to appear one after another on the next visit. Now one is shown and the rest wait until the cap
  allows the next one.
- A popup frequency cap longer than 24 hours works. The record of a shown popup was deleted after a day, so with a cap
  of a week the next popup could come the day after.
- A logged-in customer who asked for a price drop or back in stock alert gets the built-in email when no campaign uses
  that trigger. Before, the alert was used up and nothing was sent.
- Price drop alerts now also work for sales made with a catalog price rule, and for customer group
  prices. Each customer's alert follows the price of their own group and website; a guest's follows
  the price of the default store. After the upgrade the first check only records the current prices,
  so a sale that is already running is not announced as new.
- A customer can no longer change their own sales representative through the REST API.
- The "Purchased Product (SKU)" condition now works for configurable products. An order keeps the SKU
  of the chosen variant, so choosing the configurable product itself matched nobody. Segments and
  campaigns that use a configurable product's SKU start to include its buyers.
- Recommended products, "You might also like" and category or rule product blocks no longer show products
  that are disabled, sold out or not sold in the current website. The next ones on the list take their place.
- Recommendations show the product a bought variant belongs to. After a sale of a red shirt they used to link to the
  variant itself, and the link ended with a "not found" page. Product blocks skip products without a page of their own.
- Recommended products show the same price as their page. In a store that shows prices with tax the recommendation gave
  the lower price without it, and the price of a product with variants was converted to the store's currency twice.
- Reorder and offer reminders, offer expiry, credit limit alerts, win-back emails and the at-risk and
  inactive tags follow the settings of each store view. Before, the default store view's settings
  applied to every customer. If your store views have different settings, check them before updating: a
  store where a feature is on starts sending. Where a tag's feature is off, customers keep the tag they
  have.
- Review requests and the follow-up SMS or WhatsApp for an abandoned cart use the settings of the store
  view the order or cart belongs to. They used to follow the default store view for every store, so
  switching one of them off for a single store had no effect. **Check these settings on your other store
  views before updating.**
- A sales rep can be removed from a lead routing rule. Before, a row added once stayed forever, and an empty one blocked saving.
- "Score threshold crossed" campaigns now also start when a campaign or a bulk action adds the points
  that take a customer over the lead score threshold. Before, only score rules started them. They
  start once per crossing, and a campaign started this way cannot start itself again by adding
  points. Lead scoring has to be switched on, as before.
- Saving a segment again while it is being counted starts the count over with the new conditions. The
  number and the list of the old conditions used to be stored as if they were the new ones.
- The segment page no longer warns about unsaved changes right after it opens.
- The segment form shows the right fields for every condition. "CLV At Least" and "Survey Response
  Equals" had no field to fill in, so a segment using them matched nobody; open such a segment, enter
  the value and save it. "Cart Subtotal" and "Refund Total" now show the note that they only work in
  a campaign. The same amounts can be entered inside a condition group without writing JSON.
- A segment limited to chosen websites is now limited everywhere. The members list and the audience
  size respected the websites, but cart price rules, campaign conditions ("In Segment" and "Not In
  Segment"), the REST API and the storefront GraphQL query also counted customers of other websites,
  so a discount or a message meant for one website could reach customers of another.
- With SendGrid, opens, clicks, unsubscribes and spam reports are matched to the message they belong to. SendGrid leaves
  the usual message ID out of these events, so they were ignored. This works for messages sent after the update.
- The store settings are fully translated: 58 names and descriptions were missing, and about 20 more had a translation that was never shown. The new descriptions are short and no longer mention internal parts of the code.
- The stalled payment reminder is now sent after 4 hours by default instead of 24. Magento cancels
  unpaid orders on its own after 8 hours, so with the old default nobody ever got the reminder. A
  value you saved yourself is not changed: if it is above Magento's "Pending Payment Order Lifetime",
  lower it. The setting's description now explains this.
- The "Survey Response Equals" condition ignores upper and lower case everywhere. "Blue" and "blue"
  counted as the same answer in a segment's members list, but as different answers when a campaign or
  a cart price rule checked one customer.
- Churn risk and loyalty milestone tags, anniversary and inactivity campaigns and price watch follow
  the settings of each store view. Before, the default store view's settings applied to every customer.
  If your store views have different settings, check them before updating: a store where a feature is on
  starts sending. Guests' price watches follow the default store view.
- Opening the unsubscribe link in an email now shows a page with an Unsubscribe button instead of unsubscribing right
  away, so mail scanners that open every link no longer opt customers out. The one-click button in mail apps works as
  before.
- The "Send Webhook" step sent the event name `campaign_action` when its event name was left blank.
  It now sends the name of the trigger that started the campaign, e.g. `order_placed`, as its hint
  says. If your system filters on `campaign_action`, type that name into the step to keep it.
- Campaigns started by the "Webhook Received" trigger can now reach a customer. Put `customer_id`,
  `customer_email` or `email` of a registered customer at the top level of the JSON you send, and the
  emails, tags and other steps of the campaign apply to that customer. Before, such a campaign ran
  but every step that needs a customer was skipped. **Check your webhook campaigns before updating:** if the
  data you send already names a registered customer, they will start getting messages.
- A customer who replies STOP on WhatsApp is opted out of WhatsApp messages. The reply was saved in
  Conversations without a customer and nothing else happened, because WhatsApp sends the number without
  "+". If you use WhatsApp, look in Conversations for older STOP replies with no customer, and opt those
  customers out by hand.
- "Stop.", "STOP!" and the other opt-out words with punctuation around them now count too, on SMS and
  WhatsApp.
- The wishlist reminder is no longer sent to a customer who already bought a variant (e.g. a size or
  color) of the product on their wishlist.

## [1.23.1] - 2026-12-23

### Security

- A customer can no longer change their own credit limit, order spend limit or approval email through
  Magento's customer API. The protection added in 1.14.0 did not work. Admins and integrations can still
  change them. Update soon if you use credit limits or order approval.

## [1.23.0] - 2026-12-23

### Added

- Every Ordo list in the admin has a "Filters" button. The columns were already set up for filtering,
  but only the Conversations list showed the button.

### Fixed

- Filtering the Conversations list by ID or customer email no longer ends with an error.
- Filtering the Revenue Analytics list by a campaign with few or no orders no longer takes several
  seconds on a store with many orders.
- A product feed content block based on a cart price rule finds its products anywhere in the catalog
  when the rule names a SKU, category or attribute value, not only among the first 2,000 products.
- Lead scoring rules on built-in customer fields (name, VAT number, date of birth, gender and others)
  now work. "Equals" and "Contains" never matched and "Not Equals" always did; only group, website,
  store and email worked. A customer's score is corrected the next time the customer is saved.
- Lead scoring uses the customer's new data as soon as the customer is saved. A changed customer
  group or attribute used to count only from the next save.

## [1.22.0] - 2026-12-22

### Added

- Reminder sends (reorder, offer expiry, credit limit, order approval, win-back) that led to no order
  are deleted after the same number of days as campaign sends (default 365). The dashboard's sent
  counts and response rates stay the same.

### Changed

- Placing an order that needs approval no longer waits for the approval email to be sent; it goes
  out through the `ordo.automation.email` queue.
- The hourly best-seller ranking for product recommendations is read from stored sales totals
  instead of adding up every order line again.
- Tagging many customers at once no longer holds back campaigns started by a new order or
  registration: bulk triggers now wait in their own queue,
  `ordo.automation.campaign.dispatch_bulk`. If you list queue consumers by hand (in `env.php` or a
  process manager), add this one; with Magento's default setup there is nothing to do.
- Abandoned cart reminders, checkout abandonment triggers and the cart SMS/WhatsApp fallback stop
  after 4 minutes per run and continue on the next one, so a large backlog no longer holds up the
  other scheduled jobs. Checkout abandonment no longer uses up a cart's reminder when no campaign
  listens for it.
- Coupon and loyalty points expiry reminders are handed to the bulk campaign queue in batches
  instead of running every campaign inside the scheduled job, so many reminders due at once no
  longer hold up other jobs. They are not used up while no campaign listens for them.
- When the email, SMS, WhatsApp, push or webhook provider is down, campaign sends no longer hold up
  the queue: after 10 failed sends in a row each further one gets a single quick attempt and goes
  to the existing retry list, until the provider answers again.
- SMS, WhatsApp, push, webhook, ad audience and conversion requests give up after 5 seconds when the
  provider does not answer at all, instead of 30 to 60 seconds per message.
- Price drop and back in stock alerts check every subscription on each run, for up to 4 minutes,
  instead of only 200 per run. With many subscriptions a short sale could end before its turn came.
  The "Subscriptions scanned per cron run" setting is now "Subscriptions scanned per batch".
- Campaigns with the "purchased from category" condition check each customer with one small query
  instead of loading every product of the category, which matters most for top-level categories.
- Four long recalculations (segment sizes, campaign statistics, the "bought together" index and the
  product feed) run in their own cron group, `ordo_recalculation`, so they no longer hold up
  reminders and campaign steps. If your crontab lists cron groups explicitly, add
  `--group=ordo_recalculation`.
- The Reorder Cycles grid no longer reads every past order line of the listed products to show
  their names. It shows the name from the most recent order.
- Finding customers who are late with a repeat order no longer loads every reorder cycle of the store
  into memory.
- Resetting cached RFM scores for all customers at once no longer loads every customer into memory,
  and choosing the action with nothing selected shows a message instead of an error page.
- A product feed content block based on a cart price rule remembers its products for 10 minutes
  instead of searching the catalog for every page view and every email recipient. After you edit
  the rule, the block can show the old products for up to 10 minutes; flushing the cache updates
  it at once.
- The segment "Add Tag" bulk action tags 50 customers at a time instead of one by one, and the
  campaigns it starts wait in the bulk queue, not in front of new orders.
- Registration no longer waits for the welcome email: it is sent in the background by a new queue,
  `ordo.automation.email`, usually within a minute. If you list queue consumers by hand (in
  `env.php` or a process manager), add this one or the email will not be sent; with Magento's
  default setup there is nothing to do.

### Fixed

- The campaign queue process no longer uses more memory with every customer it handles, so a
  campaign for tens of thousands of customers cannot run out of memory half way.
- Shipping, invoicing or otherwise saving an older order no longer counts as a conversion of a
  campaign or reminder sent after that order was placed.

## [1.21.2] - 2026-12-21

### Changed

- Campaign comparison report: opens instantly on large stores. Sends, conversions, revenue and
  average customer value per campaign are now counted in the background every hour instead of from
  the whole send history each time the report is opened, so the numbers can be up to an hour old.
- Customer lifetime value: the nightly recalculation is about five times faster on large stores
  (38 s down to 7 s with 500,000 orders). Values are unchanged.
- Product recommendations ("customers who also bought") load in milliseconds instead of several
  seconds on large stores. They are now worked out in the background every hour and stored,
  instead of being calculated from the whole order history every time a page or email needs them.
  New recommendations can lag new orders by a few hours.
- Purchase funnel report: opens instantly on large stores. The "completed order" stage is now
  counted once a day in the background, like the other stages, instead of from the whole order
  history every time the report is opened. Existing days are filled in during the upgrade.
- Loyalty points report: opens instantly on large stores. Monthly point totals are now added up in
  the background every hour instead of from the whole points history each time the report is
  opened, so the numbers can be up to an hour old.

### Fixed

- Browse and wishlist abandonment: the checks do nothing when no campaign uses the trigger (on a
  large store the browse check used to spend about four minutes logging items nobody would be
  emailed about), and when one does, each run stops taking new customers after about four minutes
  and continues on the next (one run used to take hours).
- Customer tagging (inactive, churn risk, reorder cycle at risk): the first run on a large store no
  longer takes minutes writing tags one by one. Tags are written in bulk, and the "tag added"
  campaign trigger is only queued when a campaign actually uses it.
- Campaign statistics: the record of campaign sends no longer grows forever. Sends that never led
  to an order are deleted after a year (new setting under System Health, at least 90 days), while
  campaign totals and split-test results stay exactly the same. Sends that led to an order are kept.
- Credit limit alerts: the daily check no longer loads every customer with a credit limit. It
  first works out who is over the warning threshold, then loads only those customers (on a store
  with 20,000 credit-limit customers: memory down from ~730 MB to ~66 MB).
- Loyalty milestone tags: the first run on a large store no longer takes minutes writing tags one
  by one. Milestone tags are written in bulk, like the other automatic customer tags.
- Meta ad audiences: segments with more than 10,000 customers now sync. Meta accepts at most
  10,000 people per upload, and the whole segment used to go out in one upload; it is now sent in
  parts of 10,000 that Meta applies together as one replacement of the audience.
- Reorder reminders and offer expiry reminders: a large backlog of due reminders (for example on
  the first run after turning them on) is no longer loaded all at once, which could take minutes
  and run out of memory. Reminders are handled 500 at a time, each run stops after about four
  minutes, and the rest go out on the next run.
- Review requests: the hourly check does nothing when no campaign uses the "review request due"
  trigger (it used to log every completed order anyway, ~90 s on the first run on a large store),
  and when one does, each run stops after about four minutes and continues on the next.
- Stalled payment reminders: switching the feature on no longer emails customers about every old
  order still left in "pending payment" (on the test store 9 of 10 such emails went to orders over
  a year old). A new setting skips orders that became due more than 30 days ago (0 = no limit), and
  each run stops after about four minutes and continues on the next.
- Customer tagging: tagging many customers at once while a campaign listens for "tag added" no
  longer takes minutes (50,000 customers: about 8 minutes before, 1.5 seconds now). The campaign
  still runs for every tagged customer, in batches of 500 per background message.
- Win-back emails: on stores with many inactive customers (for example right after turning
  lifecycle emails on), the daily run no longer loads every customer at once, which could take
  minutes and run out of memory. Customers are handled 500 at a time, each run stops after about
  four minutes, and whoever wasn't reached gets their email on the next run.

## [1.21.1] - 2026-12-21

### Fixed

- Segments with a "churn risk" condition no longer keep customers who have since ordered again.
  The background workers that count segments and run bulk actions and segment campaigns kept the
  churn risk figures from their first use until they were restarted; they now refresh them on every
  segment count, the same as the other customer score conditions.
- Reorder reminders: a customer who stopped buying no longer gets the same reminder again about
  every 90 days. The reminder history cleanup added in 1.21.0 deleted the record that stops a
  repeat; it now keeps that record for as long as the customer hasn't ordered again.

## [1.21.0] - 2026-12-21

### Added

- Segment audience size can be recalculated on demand without waiting for the hourly refresh: the
  "Refresh" button on the segment edit page and the new "Recalculate Audience Size" action in the
  segment list queue the recount and return immediately. It runs in the background one segment at
  a time, the edit page shows "Recalculating..." until the new count is saved, and the list marks
  segments that are being recalculated. Repeated requests for the same segment are merged, and a
  segment counted in the last 5 minutes is not counted again. Needs the
  `ordo.automation.segment.audience_size` queue consumer (started by Magento's cron consumer
  runner by default).

### Changed

- Ad audience sync reads segment members' email addresses directly instead of loading each
  member's full customer record, so syncing a large segment takes a handful of database queries
  instead of thousands. The list sent to the ad platform is unchanged.
- The nightly cleanups of old data (visitor events, sent message history, cron run history,
  popups, notifications, survey prompts and segment bulk action records) now delete in small
  batches of 1,000 rows and stop after two minutes per run, continuing the next night. A large
  cleanup no longer locks the table for the whole delete.
- Product recommendations (order success page, on-site recommendation blocks, recommendation
  emails) no longer rank the whole order history on every page view. The store's best-seller list
  is recalculated hourly in the background and read from there, so the success page stays fast on
  big stores (about 11 s to under 0.1 s on 500k orders). A product that just started selling
  joins the best-seller list at the next hourly run.
- Campaign grid's "Attributed revenue" column is read straight from an index (about 80 ms instead
  of 0.4-0.7 s for half a million attribution rows), and no longer counts orders it never shows.
- Churn risk (the nightly churn-risk tagging and the `churn_risk_at_least` segment/campaign
  condition) now reads order history one page of customers at a time instead of loading every
  order of the store into memory at once - same results, far lower memory use on large stores.
- The average customer lifetime value on the Ordo dashboard is now calculated by the database
  instead of loading every customer's score first - same number, far less memory on large stores.
- The Cohort Retention report opens instantly instead of taking about 12 seconds on large stores
  (500k orders). Its numbers are now calculated every night instead of on every page load, so
  orders placed today show up tomorrow, and right after an update the report stays empty until
  the first nightly run.
- Campaign sends to large audiences (segment sends, inactive customers, anniversaries), the retry
  of failed sends and the resume of delayed campaign steps now stop after about 4 minutes per run
  and continue on the next run, instead of one run going on for hours on a large store. Sends to
  inactive customers and anniversaries now run hourly through the day (first run at the same time
  as before) so that a large audience is finished the same day. When a provider keeps failing
  (for example SMS is down), retries to it pause for the rest of the run after 10 failures in a
  row, while retries to other channels go on.
- The Ordo dashboard keeps the campaign results summary, the trigger performance table and the
  loyalty tier counts for one minute, like its other counters, instead of adding up the whole
  campaign and trigger history and counting customers on every page load.
- Removed four database indexes that duplicated the start of another index (price watches by
  customer and by visitor, order approvals by status, referrals by referrer). Every lookup they
  served uses the longer index instead; saving a price watch, approval or referral now updates
  fewer indexes. A test now fails if such a duplicate index is added again.
- Exit intent and "searched, no results" are sent to the store once per browser tab session (per
  search phrase), not on every page. They no longer queue campaign work when no active campaign
  uses that trigger.
- "Only N left" and "N people viewed this today" product widgets are now cacheable for a minute by
  Varnish or the built-in page cache. The low-stock check also no longer loads the whole product
  just to look up its id.
- Deleting rows in bulk from the Message Log, Reorder Cycles, Price Watch Subscriptions and Push
  Subscriptions grids no longer loads and deletes every selected row one by one. The selection is
  deleted by id in batches of 1,000, so "select all" on a big table works: 300,000 message log
  entries (and their open/click records) are now deleted in about 26 seconds instead of the page
  running out of memory and deleting nothing.
- Ordo dashboard no longer takes 20+ seconds on a new install. Until the nightly CLV job has
  run once, the "Average projected CLV" card says "Not calculated yet" instead of working out every
  customer's CLV on the spot. Likewise, a customer's RFM score (Customer 360, and percentile
  conditions checked for one customer) stays empty until the nightly RFM job has run, instead of
  ranking all customers on the spot.
- Ordo's scheduled jobs now run in their own cron group, in a separate process. A long Ordo run
  (a nightly recalculation, a large segment send) no longer delays Magento's own jobs such as
  order confirmation emails and indexers, and Ordo's daily jobs are no longer skipped as "missed"
  when they wait behind another job. Nothing to change if your server runs `bin/magento cron:run`;
  if your crontab lists cron groups explicitly, add `--group=ordo`.
- Price-drop and back-in-stock alerts: the check that runs every 15 minutes now finds the next
  batch of watched products directly instead of reading through every subscription each time,
  which kept the database busy on stores with many subscriptions.
- "Refresh Now" for the shopping feeds (dashboard and Product Feed Health page) no longer makes the
  admin wait while every store's catalog is walked (about 19 seconds for 24,000 products). It queues
  the refresh to run in the background and opens the Product Feed Health page, which shows whether
  it is queued, running or finished, with the result. A refresh that is already queued, running or
  finished in the last five minutes is not started again.
- Product feed generation (Google Merchant, Meta catalog, AI agent feed) no longer keeps every
  product of every enabled feed in memory while it walks the catalogue: on a 20,000-product store
  with all three feeds enabled peak memory drops from 412 MB to 264 MB. The feeds themselves are
  byte-for-byte unchanged, except that a product whose text cannot be encoded as JSON is now left
  out of the AI agent feed instead of making that whole feed empty.
- The Product Performance report opens in a fraction of a second instead of about 14 seconds on
  large stores (500k orders). Purchase counts are now added up in the background every 30 minutes
  (like view counts already were) instead of on every page load, so a new order can take up to 30
  minutes to show. Orders canceled later stop counting at the next run. After upgrading, the first
  runs count the existing order history (about 15 seconds per 500k orders).
- Product Performance report: counting new product views is much faster on busy stores. Views are
  now saved in one go per batch instead of one database write per product.
- Failed messages, push notifications and campaign steps that still failed after their last retry
  are kept 90 days for investigation, then deleted every night in small batches (new setting under
  System Health). Sends still being retried are not touched.
- Reminder history (which reorder, cart, browsing, wishlist, offer expiry, credit limit, points
  expiring and unpaid order reminders were already sent) is deleted after 90 days, every night in
  small batches (new setting under System Health). Where a feature still needs a record to avoid
  sending the same reminder twice, it is kept until that is no longer possible.
- Product recommendation grids (emails, on-site content blocks, cross-sell) load all their
  products in one database query instead of a full product load per product. Example: 3 products
  went from 33 database queries to 3.
- Reorder cycle calculation reads order history a page of customers at a time instead of all
  two years of order lines at once, so the nightly job no longer runs out of memory on large
  stores. The calculated cycles are unchanged.
- Reorder Cycles grid opens in seconds instead of almost half a minute on a large store.
  It now has a pager, and product names and reminder results are looked up only for the rows on
  the page you are viewing. The Product, Reminders Sent, Last Reminder Sent and Reordered?
  columns can no longer be used to sort the grid.
- "Recalculate Now" on the Reorder Cycles grid no longer recalculates inside the page request
  (15-19 seconds on a store with 500k orders). It queues the recalculation for a new background
  queue consumer, `ordo.automation.background_job` (started by Magento's cron consumer runner; a
  custom supervisor setup must add it), and the page shows "queued" / "running" and then when it
  finished and how many cycles it recalculated. Clicking again while it is queued or running, or
  within 5 minutes after it finished, does not queue it twice.
- The Revenue Analytics report opens in a fraction of a second instead of 5-8 seconds on large
  stores (500k orders). It no longer works out every customer's first order and every order's
  campaign for the whole order history on each load - only for the orders on the page. The
  Campaign, Coupon generated by and New Customer columns can no longer be sorted (sorting by them
  meant that same whole-history calculation).
- Exporting or erasing a customer's data no longer reads the whole review request history: that
  history is now indexed by customer.
- The RFM report opens in a fraction of a second instead of about 10 seconds on large stores
  (500k orders). It now shows the scores calculated every night instead of recalculating the
  whole order history on each load, and says when they were calculated (or that the first
  calculation has not run yet). The R/F/M quintiles are now the same ones Customer 360 and the
  RFM segment conditions use.
- RFM percentile campaign conditions and the Customer 360 RFM score now look up only the one
  customer being checked instead of loading every customer's stored score, so each check takes a
  millisecond instead of reading tens of thousands of rows. Results are unchanged.
- Faster per-customer order lookups on stores with many orders: inactive customers, customer
  anniversaries, lifetime value and the abandonment reminders now read a new index on the orders
  table instead of every order. On a store with 500,000 orders these lookups went from 0.8-4
  seconds to under 0.2 seconds each run.
- "Purchased product" and "purchased from category" segments are found much faster on stores with
  a long order history: the order line table gets two lookup indexes, so these checks no longer
  read every order line. Upgrading adds the indexes once (a few seconds per million order lines,
  orders can still be placed meanwhile); no columns are changed.
- The weekly sales rep digest no longer loads every tagged customer in full to read their name and
  assigned rep: on a store with 35,000 tagged customers it now prepares the digests in a fraction
  of a second with about 100 MB of memory, instead of 26 seconds and over 1 GB. The emails are
  unchanged.
- Delayed campaign steps: finding the steps that are due no longer reads every step that ever
  ran (new index), and steps that already ran are deleted after 90 days (new setting under
  System Health, "Delete finished delayed campaign steps after N days"). Steps still waiting are
  never deleted.
- The segment list's "Estimated Audience Size" column is now refreshed every hour instead of every
  15 minutes, cutting the background database load of re-counting every segment by four. The
  segment edit page's "Refresh" button still gives an up-to-the-moment count on demand. The
  audience-size history kept for each segment now gets a new entry only when the size actually
  changes, instead of one entry per segment every 15 minutes, so it no longer grows without limit.
- Segment membership is now saved whenever a segment's audience size is counted (hourly, or when
  you click Refresh next to the audience size), and the screens that need it read the saved list
  instead of working it out again each time. On a large store the RFM grid's "Matching segments"
  column, the Segment Overlap page and the segment bulk actions now respond in about two seconds
  instead of seven to twenty. Their numbers are as of the segment's last count; the Overlap page
  says so. A brand new segment shows "not calculated yet" on the Overlap page until its first
  count, which starts automatically.
- Segment broadcast campaigns now check each segment for new members at most once an hour instead
  of re-working out the whole segment every five minutes. New members of a segment get the
  broadcast up to an hour later than before.
- Bulk actions on a segment now return straight away for any segment size; the members are worked
  out in the background at the moment the action runs.
- REST API: `GET /V1/ordo/segments/:id/customers` is now paged (`pageSize`, default 1000, up to
  5000; `currentPage`, default 1) and returns members as of the segment's last count. A segment
  that has never been counted answers with an error asking to retry, and its first count starts
  automatically. Integrations that read every member in one call need to page through the results.
- The Segment Overlap page is laid out like the rest of the module: the two segment pickers and the Compare button sit on one row, and the result shows as three cards (only in A, in both, only in B) instead of a bare bullet list.
- The storefront check for new popups, notifications and surveys now slows down while there is
  nothing to show: each empty answer doubles the wait, up to 8 times the configured interval
  (2 minutes at the default 15 seconds), and it goes back to the configured interval as soon as
  something arrives or the visitor opens another page. Far fewer server requests from idle tabs.
- Storefront tracking no longer sends a "page view" request to the server on every page. Nothing
  used those records, so each pageview now makes one request fewer and writes one row fewer. The
  page view still goes to Google Tag Manager's data layer when that bridge is on.
- Storefront pop-up/notification checks keep slowing down while there is nothing to show even as
  the shopper moves between pages. Before, every new page started checking at full speed again.
- Segment blast, customer inactive and anniversary campaigns no longer re-check every customer
  one by one on every run - customers who already received the campaign are now skipped with
  one lookup per thousand customers, so a large segment blast that stays enabled no longer puts
  tens of thousands of database queries on every 5-minute run.
- Storefront tracking queues at most one "check this visitor's tags" job per visitor at a time.
  A shopper clicking through many products no longer adds one background job per click.
- The storefront visitor event table drops two indexes that duplicated existing ones (the
  customer and visitor lookups are served by the customer + date and visitor + date indexes).
  Less disk space and less work on every tracked event; no query got slower.
- Tags of anonymous visitors (who never logged in) are deleted 90 days after they were added,
  every night in small batches (new setting under Tracking). Customer tags are not affected.
- The daily win-back email job no longer loads every inactive customer's full record just to skip
  the ones who already got their win-back email; it now loads only the customers it can still
  email. Who gets an email, and what it says, is unchanged.

### Fixed

- Abandoned cart SMS/WhatsApp follow-up: switching it on no longer sends a follow-up for every
  unopened cart reminder ever sent while the cart is still open. Only reminders that became due
  in the last 48 hours get one. The cart reminder history is also cleaned up after 90 days with
  the rest of the reminder history.
- The abandoned-cart SMS/WhatsApp fallback no longer reaches customers who have already placed
  the order from that cart - it used to send them "complete your order" anyway.
- Every remaining Ordo admin grid and report (campaigns, segments, RFM, revenue analytics,
  product performance, funnel, cohort, cron run log, admin action log, price watch, push
  subscriptions and the rest - 26 in all) now loads one page of rows at a time and shows a pager.
  They used to load the whole table on every visit, so on a large store the bigger ones (one row
  per order or per customer) were slow or ran out of memory.
- Product Feed Health grid: the Store column no longer declares a store filter that could only
  ever be an empty dropdown.
- Browse abandonment: with more than one reminder allowed per product, the follow-up reminder
  never went out if the customer had viewed the product several times - each sent reminder was
  counted once per view.
- Campaigns started by another campaign's action (for example a "tag added" campaign reacting to
  an "add tag" action) now run right away. Before, on a queue consumer that stays running, they
  waited until the consumer process stopped, and were lost if it was stopped or crashed.
- Checkout abandonment now follows each store view's own settings (on/off, delay, minimum
  subtotal, maximum triggers) instead of the default store view's settings for every store, and
  skips carts abandoned more than 30 days ago (new setting "Skip carts abandoned more than N
  days ago", 0 = no limit), so turning it on does not contact customers about old carts.
- Customer lifetime value: while the nightly recalculation was saving new values, the dashboard
  and segments could briefly see no values or only part of them, and a failure halfway left them
  partly empty until the next night. The new values now replace the old ones all at once.
- On-site content blocks no longer show stale prices or content behind the full-page cache.
  Pages showing a block are now refreshed when one of its products changes, or when the block
  itself is saved or deleted, instead of waiting for a full cache flush.
- Customer inactive campaigns: a customer who never came back got the same win-back campaign
  again every time the refire cooldown passed (every 30 days by default). It now goes out once
  per inactivity spell and only fires again after the customer has ordered again and gone
  inactive once more, as the campaign builder already described.
- The Purchase Funnel Report admin page (linked from the Ordo dashboard) shows its daily funnel
  grid again - it used to show only a "Not registered handle" error.
- Loyalty points expiry no longer takes points a customer earned recently. When old points had
  already been spent on a reward, their expiry date used to remove fresh points instead; now only
  old points that are still unspent expire. Expiry also runs much faster on large stores and can
  no longer overlap with a customer redeeming points at the same moment.
- Message Log grid now loads one page of rows at a time and shows a pager. It used to load the
  whole log on every visit, which ran out of memory on a store with a few hundred thousand sent
  messages. Its row count (and the Conversations grid's) no longer looks up every row's customer
  unless you filter by customer.
- The scheduled reorder cycle recalculation and product feed refresh no longer run at the same
  time as the same work started with "Recalculate Now" / "Refresh Now" in the admin. Whichever
  starts second waits for the next turn instead of doing the whole heavy job twice at once.
- Order approval reminders now escalate when order approval is switched on for only some store
  views. Held orders were already stopped per store view, but the reminder job only looked at
  the default store view's settings, so if approval was off there, stale approvals in the other
  stores were never escalated. Escalation timing, reminder cap and escalation chain are now also
  read from each order's own store view.
- Personalized on-site content blocks (recommendations) now show each logged-in customer their
  own products on cached pages. Before, everyone saw the guest version behind Varnish or the
  built-in page cache. The page stays cached; logged-in customers load their part with one small
  request, and guests make no extra request.
- Price-drop and back-in-stock alerts are retried after a failed send. If sending the alert
  failed (for example the mail server was briefly unreachable), the watch already remembered the
  new price or stock status, so the next scan saw nothing new and the alert was never sent. A
  failed send now puts the watch back exactly as it was, and the next scan sends it again.
- Shopping feeds for catalogues bigger than a couple of thousand products were cut off at 64 KB,
  so the served feed was broken XML while the feed health grid still showed the run as a
  success. The cached feed now holds the whole catalogue.
- Product Feed Health grid: the Store column shows the website, store and store view on separate
  lines instead of raw `<br/>&nbsp;` markup.
- Free gift records are now removed together with their cart line, both when the customer
  removes the gift from the cart and when Magento deletes old carts. Before, they stayed in the
  database forever; records already left behind are removed once on upgrade.
- Product recommendations in campaign emails now always show the current price. The background
  process that sends campaigns kept every recommended product in memory for as long as it ran, so
  a price changed after it started was not reflected (and its memory use kept growing with every
  product it had ever recommended).
- Recurring-schedule campaigns now run at the time the admin typed, in the store's own timezone -
  "every Monday at 08:00" used to be read as 08:00 UTC, so a store in Warsaw got it at 09:00 or
  10:00 local time (and a schedule near midnight could land on the wrong day). The field is now
  labeled "store timezone", like the one-off scheduled date, and its hint no longer claims that a
  minute off the 5-minute grid never runs.
- Segment bulk actions (add a tag, add points) no longer skip most of a batch after the
  background worker is killed mid-run (out of memory, deploy, forced restart). The whole batch of
  up to 500 customers was marked as done before any of them was processed, so when the queue
  retried the batch, every customer the crashed run never reached was silently skipped. Customers
  are now marked in small groups of 50 just before they are processed, so a crash can affect at
  most one such group.
- An email using "send at the customer's best time" no longer gets postponed forever when that
  best time falls inside quiet hours - it now waits for the best time once, then goes out when
  quiet hours end.
- Deleting a campaign now also deletes its records of which customers it already reached through
  the inactivity, anniversary and segment blast triggers; records left behind by campaigns
  deleted earlier are removed once on upgrade. Anniversary records from before last year are
  deleted nightly, since only the current year is ever checked.

## [1.20.0] - 2026-12-18

### Added

- Abandoned cart reminders skip carts abandoned more than 30 days ago (configurable per store view, 0 = no limit), so turning the feature on doesn't email customers about carts they left months ago.
- The abandoned cart email's "Return to cart" button now brings the cart back even when the email is opened in another browser or on another device. Guests get their cart restored directly; customers with an account are asked to sign in first.
- Coupons generated by a campaign can now be valid for a set number of days ("Valid for (days)" on the Generate coupon action), and a new "Coupon Expiring Soon" campaign trigger reminds the customer a few days before an unused coupon runs out (3 by default, under Stores > Configuration > Ordo Automation > Coupon Expiry).
- The admin now shows a warning at the top of every page when Ordo's scheduled jobs have stopped running or its queued campaign work is stuck, since without them no reminder or campaign is sent. On by default; Stores → Configuration → Ordo Automation → Engagement & Retention → System Health.
- GraphQL: a headless storefront can now get the customer's referral code and share link (`ordoReferralCode`) and their "Save to Google Wallet" loyalty card link (`ordoGoogleWalletPass`), the last two loyalty features that were only reachable through REST or the classic storefront.
- A new "My Points" page in the customer account shows the loyalty points balance and history, lets the customer exchange points for a coupon with one click, and shows their referral link. It appears in the account menu only while loyalty points are switched on.
- The newsletter signup popup supports double opt-in: when Magento's "Need to Confirm" newsletter option is on, the popup asks the visitor to check their inbox and click the link, instead of closing without a word.
- REST API: read segments, who is in a segment, which segments a customer is in, and the message log (what was sent to whom, with status), for ERP, BI and CRM integrations. Read-only; see API.md.
- Review request: new "Skip orders that became due more than N days ago" setting (default 30, 0 = no limit), so switching the feature on no longer sends review requests for the whole order history.
- Cart price rules can now target an Ordo segment: a new "Customer is in Ordo segment" condition (is / is not) in the rule's conditions, so a discount can go to VIPs, lapsed customers or any other segment without generating coupons.
- Send test mode for staging and test copies of a store: all emails go to one test address and SMS, RCS, WhatsApp and push messages are only logged, so no real customer is contacted. Stores → Configuration → Ordo Automation → Messaging Channels → Test Mode.
- A weekly summary email for the store owner: every Monday, the messages Ordo sent in the last 7 days, the orders and revenue that followed, the best and the weakest campaign, and anything that needs attention. Off by default; switch it on under Engagement & Retention → Weekly Summary Email.
- Wishlist abandonment skips items added to the wishlist more than 30 days ago (configurable, 0 = no limit), so turning the feature on doesn't contact customers about items they saved months ago.

### Changed

- Browse and wishlist abandonment campaigns now send one message per customer, about the newest product, instead of one message per product viewed or wishlisted.
- The reorder reminder email now names the product and links straight to its page in the customer's store view, instead of showing the SKU and linking to a store search. The "send now" button in the admin also no longer sends a broken link.

### Fixed

- Abandoned cart reminders now follow each store view's own settings. Before, the default store view's settings applied to every store, so turning reminders off there turned them off everywhere.
- Admin users whose role does not give access to an Ordo page can no longer read that page's grid or form data through Magento's background data requests.
- Exporting and re-importing a campaign now keeps its control group (holdout) and its exit conditions. Before, the imported copy had neither.
- A cart price rule with "Customer is not in Ordo segment" no longer gives the discount to everyone when that segment is disabled; a disabled segment now matches nobody in cart rules too, the same as in campaigns.
- Clearing an optional field of a segment or campaign condition (for example the SKU of "Event Occurred") and saving now actually removes the old value.
- A disabled segment no longer matches anyone when a campaign or another segment uses it as a condition. Both "in segment" and "not in segment" now leave it out, so switching a segment off never makes a campaign suddenly reach every customer.
- The campaign message frequency cap now uses the setting of the customer's own store view. Before, a cap set only for one store view was ignored.
- An admin or integration access key no longer works as a customer login for Ordo's customer features over REST and GraphQL (loyalty points, communication preferences, offers and similar). Before, such a key was treated as the customer with the same number.
- Clicking Save Campaign on a campaign with an A/B split no longer replaces the split with a single action.
- Clicking Save Campaign on a campaign with a condition group (AND/OR) no longer turns the group into a "Has Tag" condition or empties it.
- Removing a price-drop or back-in-stock alert through the headless (GraphQL) API now needs a signed-in customer or the visitor's own id. An anonymous request can no longer remove other shoppers' alerts.
- Reorder reminders now work for products with variants (for example sizes or flavours). Before, a reorder pattern was never detected for them.
- A reorder reminder is now sent once per expected reorder date. A customer who stopped buying no longer gets the same reminder every day.
- A one-off scheduled campaign and a segment send's start time now go out at the entered time in the store's own timezone, as the field label says. Before, the time was read as UTC, so a store in Poland sent 1-2 hours late. If you entered UTC times to work around this, adjust them after upgrading.
- SMS, RCS and WhatsApp campaign messages now go out with the sender number and account set for the customer's own store view. Before, the default store view's settings were always used.

## [1.19.1] - 2026-12-16

### Fixed

- With "Maximum reminders" above 1, follow-up abandoned cart, checkout, browse and wishlist
  reminders went out at every cron tick (e.g. three cart emails within an hour) instead of being
  spaced out. Each follow-up now waits the configured delay after the previous reminder.
- Registration and first-order anniversary campaigns no longer fire on day zero: a customer who
  registered (or placed a first order) earlier the same day matched today's month and day and got
  a "happy anniversary" message hours later. Only dates from previous years count now.
- Campaign email and push actions now respect the channel being switched off for the customer's own store view, not only the default setting.
- Customers born (or registered, or with a first order) on 29 February now get their anniversary campaign on 28 February in non-leap years, instead of only once every four years.
- The Flow editor now saves actions in the order they are connected on the canvas, not the order they were added.
- Flow editor undo/redo no longer resets what was typed into node fields (type, params, delay) to
  their page-load values: each snapshot now carries the nodes' current field state, and field
  edits are undo steps of their own. Ctrl/Cmd+Z inside a node's text field is left to the
  browser's own text undo instead of stepping the whole canvas back.
- Free gifts are no longer removed from (or wrongly kept in) the cart of a customer browsing in a
  currency other than the store's base currency: the check that trims gifts after a cart change
  compared the base-currency tier thresholds with the display-currency subtotal.
- The GA4, Meta and webhook campaign actions now use the settings of the order's (or customer's) own store view, not only the main setting.
- The daily clean-up of the message log no longer scans the whole table: the message log now has an index on its send date.
- Saving a campaign with the plain "Save Campaign" button no longer wipes its trigger settings (e.g. the number of inactive days, or a schedule).
- Quiet hours set (or switched off) for a single store view now apply to that store view's customers, not only the main setting.
- Recurring-schedule campaigns whose minute isn't a multiple of 5 (e.g. `7 9 * * *`) never fired,
  and any run was skipped when Magento's cron started late: the 5-minute scan only fired on an
  exact minute match. Each scan now fires the latest matching minute from the last 15 minutes
  that hasn't fired yet; a schedule missed by longer than that is skipped, not replayed hours late.
- Customer-inactive, anniversary/birthday and segment-blast campaigns ignored a campaign's website
  scope, so a campaign limited to one website also reached customers of every other website.
  They are now filtered by the customer's website, the same way event-triggered campaigns are.

## [1.19.0] - 2026-12-15

### Added

- `cart_subtotal_gte` campaign condition - gates a `cart_abandoned`/`checkout_abandoned` campaign
  on the abandoned cart's subtotal, which both triggers already passed but nothing read. Lets a
  store run value tiers (e.g. a bigger coupon only above a given subtotal). Shares its logic with
  `order_total_gte` via `AbstractContextAmountAtLeast`.
- `customer_group_is` campaign/segment condition - matches customers in a selected Magento
  customer group (e.g. Wholesale vs. Retailer). See
  `docs/adr/0097-customer-group-condition.md`.
- Condition groups in the campaign Flow editor - a "Group (nested AND/OR)" condition node holds
  its own rows matched with All (AND) or Any (OR), and a row can itself be a group, so a campaign
  can say e.g. "tagged VIP **or** order total ≥ 100" without a second campaign. Saving rejects an
  empty group (it would never match). See `docs/adr/0098-flow-editor-condition-groups.md`.
- `refund_total_gte` campaign condition - gates an `order_refunded` campaign on the refund's own
  amount (not the order total), e.g. a personal apology only for large refunds. Same base class as
  `cart_subtotal_gte`.
- `remove_tag` campaign action - the counterpart of `add_tag`: removes the listed tags from the
  customer (e.g. drop a "cart abandoner" tag once they order). Tags the customer doesn't have are
  skipped. Shares `add_tag`'s param handling via `AbstractTagListAction`.
- Segment form: `Customer Group Is` and `Country Is` conditions now have their own fields (a
  customer-group dropdown and a country-codes input), both in top-level rows and inside nested
  groups, instead of needing hand-written Params JSON.

### Changed

- Condition type dropdown: `Country Is` and `Customer Group Is` now sit in a new "Customer Profile"
  category and `Survey Response Equals` under "Score & Engagement", instead of the catch-all
  "Other" group. The nested group panel in the segment form now shows the same categories instead
  of one flat list. A unit test fails if a newly registered condition type has no category.
- Checking whether a customer is in a segment (`in_segment`/`not_in_segment`) runs one query
  fewer: `SegmentMatcher` no longer runs a `COUNT` before loading the same condition rows. Measured
  on a dev install: 100 checks of a one-condition segment went from 400 to 300 queries.
- A unit test now fails when a translation file lists the same text twice. Magento silently uses
  the later row, so a duplicate could change an existing label's translation unnoticed.

## [1.18.0] - 2026-11-29

### Added

- Segment condition groups can now nest to arbitrary depth, not just one level - `GroupWalker`/
  `ConditionGroupEvaluator` already supported it, so this lifts a UI/save-path-only restriction.
  See `docs/adr/0095-arbitrarily-deep-condition-groups.md`.
- `ordoMySegments` GraphQL query - lets a headless/PWA storefront read which segments the logged-in
  customer currently matches, the way `ordoOffers`/`ordoCreditLimit` already expose offer/credit-limit
  state. New opt-in "Customer-facing" flag on segments controls what's exposed. See
  `docs/adr/0096-graphql-my-segments.md`.

### Changed

- Saving a campaign with an `send_sms`/`send_whatsapp`/`send_push` action whose channel isn't fully
  configured now shows a non-blocking admin warning naming the unconfigured channel(s), instead of
  silently no-opping forever at dispatch time.
- The Setup Guide now has a real admin menu entry, reachable even after its dashboard banner hides
  itself once setup is complete.

## [1.17.0] - 2026-11-28

A sixth brainstorm pass against current cart-recovery and zero-party-data preference-center
trends, with every candidate grepped against the actual codebase before being listed, turned up
four real gaps: a stronger-signal checkout-abandonment trigger, a first-purchase anniversary date
source, a detractor-NPS-to-lead-routing connector, and a per-customer self-service message-
frequency preference. Verifying the first of those also surfaced a real, pre-existing dedup bug
affecting two unrelated crons.

### Added

- `checkout_abandoned` campaign trigger - a stronger, later-funnel signal than `cart_abandoned`:
  fires for a quote whose owning customer reached checkout and has had no order since, distinct
  from a shopper who only added to cart. New `Cron\SendCheckoutAbandonmentReminders`, dispatch-only
  (no built-in reminder), capped per quote. See `docs/adr/0092`.
- `first_order` date source for the `customer_anniversary` campaign trigger - lets a store build
  an anniversary campaign off a customer's first purchase date (`MIN(sales_order.created_at)`),
  not just date of birth or registration date. See `docs/adr/0091`.
- `nps_score_at_most` campaign condition + `assign_lead_routing_rule` campaign action - lets a
  store escalate a detractor NPS/survey response straight to the lead-routing engine from the
  campaign builder, off any trigger, not just the two hardcoded real-time events this previously
  required. See `docs/adr/0093`.
- Per-customer self-service message-frequency preference - a new field on the storefront
  "Communication Preferences" page lets a customer tighten (never loosen) how many marketing
  messages they receive across every channel combined, on top of the existing admin-wide cap.
  See `docs/adr/0094`.

### Fixed

- **Campaign/segment-blast claim dedup**: `DispatchCustomerAnniversaryCampaigns` and
  `DispatchSegmentBlastCampaigns` built their claim-table "already dispatched" check with a bare
  column name instead of the `column = ?` condition format `ReminderLogStore::countMatching()`
  requires - once either claim table held even one row, the check silently degraded to a
  truthy-column test that falsely matched every OTHER (customer, campaign) pair too, blocking
  every dispatch but the first one ever made. `DispatchCustomerInactiveCampaigns` already used the
  correct format; both fixed to match, with a regression test proving a pre-existing unrelated
  claim row no longer blocks a different customer's dispatch.
- **Best-seller recommendation ties**: `ProductRecommender`'s best-seller fallback (used by the
  cross-sell widget and the `AddProductRecommendations` campaign action) sorted only by total
  quantity sold, with no secondary key - two SKUs tied on quantity (the common case for a
  low-volume store, or right after a fresh install) sorted in an unspecified order that MySQL
  resolved as oldest-inserted-row-wins in practice, so a genuinely-just-sold SKU could stay
  permanently crowded out by older, equally-low-volume ones. Found while verifying this same
  release, via a full MFTF run that had actually been red since 2026-11-25. Now breaks ties by
  each SKU's own most recent sale.

## [1.16.0] - 2026-11-25

A full audit of where this module mixes order currencies found 7 real bugs; a parallel audit for
new feature/optimization candidates turned up a currency-unrelated segmentation gap, an
acquisition-source capture gap, and a real performance issue in on-site behavior tracking.

### Added

- New `country_in` campaign/segment condition - matches a customer whose default billing
  address is in a given list of countries. See `docs/adr/0084`.
- `utm_source`/`utm_campaign` acquisition-source capture - automatic, like the existing
  `page_view` tracking, no theme integration needed. Tags the visitor/customer
  (`utm_source_google`, `utm_campaign_summer_sale`, ...) so an existing "Has Tag" campaign/segment
  condition can already target "came from campaign X" with no new condition type. See
  `docs/adr/0085`.

### Changed

- `VisitorAggregator` (on-site behavior tracking) now bounds its per-event aggregation query to
  the configured tracking retention window, instead of scanning a customer/visitor's entire
  retained event history on every single tracked event. Two new indexes
  (`ordo_visitor_event.customer_id`/`visitor_id` + `created_at`) back the bounded query.

### Fixed

- **Currency mixing**: 7 places that summed or compared `sales_order.grand_total` (the order's
  own currency) instead of `base_grand_total` across a multi-currency/multi-website install - B2B
  spend-limit approval holds, the `OrderTotalAtLeast` campaign condition, loyalty points earned
  per order, CLV projection, campaign revenue attribution, the Customer 360 lifetime order total,
  and the RFM admin grid's own monetary column (which could show a different number than the one
  actually deciding RFM segment membership).

## [1.15.0] - 2026-11-25

Two new storefront theme-integration points, both following this module's own established
"theme calls a documented `window.ordo*` function" shape rather than a native Magento UI
component customization.

### Added

- New order thank-you-page cross-sell widget (`window.ordoRenderCrossSell(orderId,
  containerSelector)`), reusing the same product-recommendation logic and markup a campaign
  email's recommended-products block already uses. See `docs/adr/0082`.
- New channel-consent-capture endpoint (`window.ordoCaptureChannelConsent(channel, consented)`)
  for a logged-in customer - the typical use case is an SMS/WhatsApp marketing-consent checkbox
  at checkout, closing a real TCPA-style gap (this module's own consent register otherwise
  defaults to opt-out for SMS, with no storefront touchpoint to opt in explicitly). See
  `docs/adr/0083`.

## [1.14.0] - 2026-11-24

A continuation of the full-repo audit/`/simplify` sweep that produced 1.13.0.

### Fixed

- **Security**: closed a guest-id-0 GraphQL bypass in `OfferManagement::selfExtend()`.
- **Security**: closed a customer self-escalation path on B2B credit/spend limits.
- **Security**: GDPR export/erase was missing `ordo_segment_bulk_action_claim`.
- **Security**: closed an ACL-scope bypass on email template draft/publish/restore.
- `SegmentBulkActionConsumer` permanently skipped a customer after a transient failure instead of
  retrying them on redelivery.
- The `order_placed` campaign trigger fired on every order save, not just creation.
- A failed `scheduleResume()` write wrongly re-queued an already-succeeded chain.
- `EscalateStalePendingApprovals`'s rollback silently wrote nothing on a failed send.
- The offer expiry reminder filter used `eq` instead of `lteq`, so a missed cron tick never
  caught up.
- `GenerateCoupon` swallowed its own exception, defeating the dispatcher's fail-closed design.
- `CampaignEntryGuard` couldn't see a customer's own retry-queue entry.
- `ExpireOverdueOffers` had no feature-toggle check.

### Changed

A full-repo `/simplify` sweep: deduplicated repeated logic into shared helpers (no behavior
change), and batched several more per-row queries into one.

- Extracted `CustomerIdResolver::requireCustomerId()`, `RandomTokenGenerator`,
  `AbstractSaveProcessorAuditPlugin`, and `TwilioSignatureValidator`, each replacing 2-3 near-
  identical hand-written copies.
- Moved `getConditionLogic()`/`setConditionLogic()` onto the shared `Campaign`/`Segment` base;
  gave `RendersEditPageTrait` its own `activeMenu()` hook instead of a hardcoded value.
- Batched `ScoreRule\DataProvider`'s website lookup, `Controller\Email\StatusCallback`'s per-event
  `MessageLog` lookup, `ConsentManager`'s per-channel topic-consent lookup, and
  `EmailTemplateVersion\MassRestore`'s per-row live template load - one query per page/request
  instead of one per row.
- Cached `GoogleOAuthTokenProvider`'s access token across one cron run and
  `ProductRecommendationRenderer`'s product loads by SKU.
- `Rfm\Grid\Collection`'s `rfm_score` is now computed from a wrapped derived table instead of a
  window-function alias that couldn't compose within one `SELECT`.
- Batched `Controller\WhatsApp\Webhook`'s per-entry `MessageLog`/template lookups and
  `SegmentBulkActionConsumer`'s per-customer claim INSERT - one query per batch instead of one
  per entry/customer.
- Extracted `Model\Shared\WebsiteScopeSaver` (shared by `CampaignSaveProcessor`/
  `SegmentSaveProcessor`) and `AbstractProductFeedGenerator` (shared by the Google/Meta/AI-agent
  feed formats), each replacing 2-3 near-identical copies.
- Cached `MatchingSegments`' resolved segment names for 60s and memoized
  `FunnelViewModel::getFunnelRows()` across repeated calls on the same request; hoisted
  `Flow::getFlowDataJson()`'s trigger/condition/action label maps out of their own per-row loops.
- Generalized `AbstractEntityActionsColumn` with two configurable hooks (which field names the
  row, and extra row actions beyond edit/delete) so `EmailTemplateDraftActions` no longer needs
  its own from-scratch `prepareDataSource()`.
- CI now caches the installed Magento `vendor/` tree across API/integration/MFTF/ZAP test runs,
  instead of a from-scratch install on every run.

## [1.13.0] - 2026-11-23

A full-repo security/correctness audit, plus the OpenSSF Best Practices Badge (Silver achieved)
and OpenSSF Scorecard work it led to.

### Added

- Coverage-guided fuzzing (`nikic/php-fuzzer`) of `Model/Condition/GroupWalker`, the shared
  AND/OR/nested-group tree-walk behind every campaign/segment condition evaluation. See ADR 0080.
- Keyless release signing (cosign/Sigstore) and SLSA build provenance for every tagged release
  from this one onward — no persistent private signing key anywhere. See ADR 0081 and
  `SECURITY.md`'s "Verifying a release".
- `GOVERNANCE.md`, `CODE_OF_CONDUCT.md`, and a Developer Certificate of Origin (DCO) policy
  (`git commit -s`, required going forward).
- `docs/ASSURANCE_CASE.md` — what this project protects against, how, and what it explicitly
  doesn't, stated plainly.
- A documented backup-maintainer arrangement for repo-level continuity (issues, PRs, releases) if
  the primary maintainer is unavailable.
- OpenSSF Best Practices Badge: Silver achieved (Passing badge also added this release).
- A per-store enable toggle for the `send_email` channel (defaults on, so existing installs keep
  sending exactly as before).

### Fixed

- **`BlockOverLimitCheckout` (B2B credit-limit checkout gate)**: a real TOCTOU race — converted
  from a before- to an around-plugin holding a per-customer MySQL named lock across the real
  `placeOrder()` call, so two near-simultaneous orders for the same customer can no longer both
  pass the credit-limit check before either actually commits.
- **Order-approval email links**: corporate email-security-gateway link prefetch (Microsoft
  Defender Safe Links, Proofpoint, Mimecast) could silently burn the single-use approve/reject
  token before the real recipient ever saw the email. GET now only renders a confirmation page;
  the actual decision requires a POST. See ADR 0078.
- **Segment bulk actions**: a queue-redelivery double-apply gap. See ADR 0079.
- Claim races in several tag-gated crons (churn risk, inactive, reorder-cycle-at-risk, loyalty
  milestones); a send failure in another cron no longer fails silently.
- `AiAgentQuoteManagement::getQuote()` had no cap on the items array size.
- Re-importing an exported campaign could drop split actions.
- The unauthenticated email-capture endpoint had no rate limit.
- `TriggerOutcomeLogger::getStats()` summed the wrong total column.
- A deferred (quiet-hours/`delay_minutes`) campaign send no longer incorrectly continues the rest
  of its own action chain.
- **Loyalty points redemption**: a TOCTOU race, plus an unrelated N+1 query in expiry handling.
- Admin button confirm messages didn't escape quotes/backslashes.
- GDPR export/erase was missing 3 tables that carry `customer_id`.
- A real dependency vulnerability (`glob`, GHSA-3g3m-2fjr-6pw4) in the JS coverage toolchain.
- `LICENSE` had an embedded paragraph that broke GitHub's own license-file parsing.
- **SSRF**: closed in `send_webhook`'s admin-configured outbound URL; `RssFetcher`'s own SSRF
  guard consolidated onto the same shared validator instead of a second, parallel check.
- Closed TOCTOU/race-condition gaps in: referral-conversion reward crediting, order-approval
  escalation reminders, lead assignment on a routing rule's very first use, and scheduled
  campaign trigger firing.
- `DispatchCustomerInactiveCampaigns`' claim rollback now scopes to the one row a failed dispatch
  actually inserted, instead of wiping that customer's whole cooldown history.
- A customer-tagging failure no longer crashes `customer_register_success`.
- `Referral`'s first-order check now excludes canceled orders.
- Opted-out `send_email` skips are now recorded in the message log instead of silently vanishing.
- Two queue consumers (`VisitorAggregationConsumer`, `SegmentBulkActionConsumer`) no longer let a
  decode/processing exception escape uncaught.
- 6 table-level `db_schema.xml` comments with an embedded apostrophe that broke a fresh
  `setup:install`.
- `scripts/ci-green.sh`'s own self-referential check-run exclusion never actually matched (wrong
  check-run name), so this very release's own automated cut was stuck "not green" indefinitely
  until found and fixed.

### Changed

- Deduplicated the recurring "scan rows, claim, dispatch/send, roll back on failure" boilerplate
  across most of `Cron/`/`Observer/` into a handful of new shared abstracts and one new
  `CustomerTagManager::syncTagForSet()` helper - no behavior change, same claim/rollback/log
  semantics everywhere, just no longer copy-pasted per feature.
- `WhatsAppSignatureValidator` now delegates to the shared `WebhookSignatureValidator`; GraphQL's
  guest-customer-id guard consolidated across 3 Management classes into one resolver.
- Batched the per-row "already sent" exclusion pre-filter in 3 reminder crons, and the
  overdue-offer expiry sweep, instead of one query per row; `RetryFailedCampaignActions` now
  shares one campaign lookup memo across a whole run instead of re-fetching per row.

### Security

- `release.yml` no longer triggers on `workflow_run` — moved to `workflow_call`, invoked directly
  from each CI workflow's own last job. A fork cannot push to this repo's `main` branch at all, so
  there is no longer an externally-reachable SHA for the release automation to ever act on
  (structural fix, not just a guard condition). Closed OpenSSF Scorecard's Dangerous-Workflow
  finding for real. See ADR 0077.
- CI migrated off the permanently dead `ppa:ondrej/php` to `packages.sury.org`.
- OpenSSF Scorecard's Branch-Protection check can now read this repo's real branch protection
  settings (a scoped, read-only fine-grained PAT) instead of erroring out blind; branch protection
  itself was also hardened (pull requests required before merging, branches must be up to date,
  enforced for administrators too).
- The `sonar` CI check now actually fails when SonarCloud's own Quality Gate doesn't pass -
  previously it only submitted the analysis and always reported success regardless of findings.
- Added `.github/CODEOWNERS`, making the already-enabled "require code owner review" branch
  protection setting mean something (it had nothing to match against before).
- Enabled private vulnerability reporting and tag protection rules for `v*` release tags.
- CI workflows now also trigger on `merge_group`, in case a future merge queue needs it.

## [1.12.0] - 2026-11-23

### Added

- **Segment blast campaign trigger** (`segment_blast`) — a one-time/scheduled "send this campaign
  to a segment" trigger: dispatches once per customer currently matching a chosen segment,
  optionally delayed to a future date/time, dispatched at most once ever per customer regardless
  of how many scans it takes to cover a large segment. See ADR 0075.
- **On-site search "no results" campaign trigger** (`search_no_results`) — reacts to a storefront
  search that returned zero results, the same two-hop tracking-endpoint-to-queue shape as the
  existing exit-intent trigger. See ADR 0076.

## [1.11.1] - 2026-11-16

### Fixed

- **`CampaignDispatcher::resumeScheduledAction()` had no exception handling at all** around the
  resumed action - a throw from a `delay_minutes`-deferred or quiet-hours-deferred action escaped
  uncaught straight to `Cron\RunScheduledCampaignActions`, which retries from the same resume
  point and could re-run already-succeeded actions earlier in the same chain. Now caught, logged,
  and the rest of that campaign's own action chain stops - consistent with how an unknown
  condition/action type already failed closed, extended to a known type's own thrown exception.
  See ADR 0068.
- **`OllamaClient` could throw instead of failing soft** - the rate limiter's own `throttle()`
  call ran before the `try` block wrapping the actual HTTP request, so a throttle-store failure
  (e.g. a transient DB error) escaped uncaught instead of being treated the same fail-soft way
  this class documents for every other failure mode ("never throws").
- **N+1 product loads in the price-watch scan crons** (`ScanPriceDropAlerts`/
  `ScanBackInStockAlerts`) - `AbstractPriceWatchScanCron` loaded one product per watch row even
  when many rows in the same batch watched the same product; now batch-loaded once per distinct
  product via `ProductRepositoryInterface::getList()`, mirroring this module's existing
  `CustomerMapBuilder` batch-load shape.
- **Forged customer tags via CSRF on `Controller\Track\Event`** — unlike every other
  `Controller\Track\*` endpoint, `Event::validateForCsrf()` unconditionally returned `true` even
  for a logged-in request. A forged cross-site POST could bind an attacker-chosen
  `event_type`/`event_key` to a real, authenticated `customer_id`; once `VisitorAggregator`'s
  threshold was crossed, it permanently tagged that customer's account from it - a first-class
  input to this module's own campaign/segment targeting and ad-audience sync. Same shape as the
  push-subscription hijack fixed above (and previously), now closed the same way: delegated to
  `Model\Track\VisitorIdentityResolver::validateForCsrf()` (skips the check for anonymous
  requests, checks Origin/Referer for a logged-in one). `DismissNotification`/
  `SubmitSurveyResponse` had the same gap but with no cross-account impact (ownership is already
  checked before acting) - tightened for consistency.

## [1.11.0] - 2026-11-15

### Added

- **Storefront widget for `generic_survey` questions** — `tracker.js`'s `renderSurvey()` now
  renders a free-text input or choice buttons for a `generic_survey` prompt's `question_type`
  (previously it only ever rendered the legacy 0-10 NPS row, even for a text/choice question),
  and the GraphQL `submitOrdoSurveyResponse` mutation gained a `responseText` arg (mirroring the
  REST transport's own `question_type` branching), closing the gap ADR 0061 explicitly left open.
  See ADR 0064.

### Fixed

- **Product performance report grid's live `sales_order_item` join had no real-database test** —
  only ever unit-tested against a mocked connection. New
  `Test/Integration/ProductPerformanceGridCollectionTest` proves the real purchase-count join
  (summed, canceled orders excluded) and the NULLIF-guarded abandon rate against a real database.

## [1.10.0] - 2026-11-14

### Added

- **Gamified "spin the wheel" reward popup** — `ShowPopup`'s params gain an optional
  `reward_tiers` array of `{label, weight, coupon_rule_id}` entries; a new
  `Model\Campaign\RewardTierSelector` picks one with a real, re-rolled-per-delivery random weight
  (deliberately not `SplitVariantSelector`'s sticky-per-customer determinism), and a tier with a
  `coupon_rule_id` gets a real single-use coupon minted via the existing `Model\CouponGenerator`.
  Frequency-capped by `ShowPopup`'s own existing cap, so a visitor can't just keep re-spinning.
  `view/frontend/web/js/tracker.js` renders a brief spin reveal and a copyable coupon code,
  dependency-free. See ADR 0063.
- **Digital loyalty wallet pass (Google Wallet)** — a logged-in customer's "My Offers" account
  page now has an "Add to Google Wallet" button producing a real, RS256-signed "Save to Google
  Wallet" link embedding their live points balance (`LoyaltyPointsManager`) and tier
  (`LoyaltyTierCalculator`) as a scannable membership card (`Model\Wallet\GoogleWalletLoyaltyObjectBuilder`/
  `GoogleWalletJwtBuilder`/`GoogleWalletPassLinkBuilder`), no vendor SDK - same hand-rolled-protocol
  precedent as `Model\Push\WebPushCrypto`. Also exposed over REST
  (`GET /V1/ordo/loyalty-wallet-pass/google`) for a headless/PWA storefront. Apple Wallet is
  deliberately out of scope for v1, and real on-device verification is a permanent, accepted test
  gap, same class as the existing Google Ads Customer Match/WhatsApp Business verification gaps -
  see ADR 0062 and `ROADMAP.md`'s "Test coverage" section.
- **Zero-party-data survey question (text/choice)** — a new `generic_survey` campaign action
  (`Model\Campaign\Action\GenericSurvey`) asks a free-text or multiple-choice question, on the
  same `ordo_survey_prompt` claim/deliver/respond lifecycle as the existing `nps_survey` action
  (three new nullable columns: `question_type`, `choices`, `response_text`), and a new
  `survey_response_equals` segment/campaign condition
  (`Model\Campaign\Condition\SurveyResponseEquals`) reads back the customer's most recent
  answered row for that specific question. `nps_survey`/`nps_score_at_least` are completely
  unchanged. The storefront widget (`tracker.js`) still only renders the legacy 0-10 NPS prompt —
  rendering a text/choice question in the bundled widget is a known, separate follow-up. See ADR
  0061.
- **Two-way conversation replies** — an admin can now reply to an inbound SMS/WhatsApp message
  directly from the "Conversations" grid: a new `Controller\Adminhtml\ConversationMessage\Reply`
  (POST) re-checks consent via `ConsentManager` and calls `SmsSenderInterface`/a new
  `WhatsAppSender::sendFreeform()` directly, based on the original message's own channel, through a
  new `Model\Conversation\OutboundReplySender` service — `InboundMessageProcessor` itself stays
  receive-only and unchanged. A new `direction` column on `ordo_conversation_message` (default
  `inbound`, zero backfill) lets the grid render both directions. See ADR 0060.
- **Wishlist abandonment reminder** — new `Cron\SendWishlistAbandonmentReminders` scans Magento
  core's own native `wishlist`/`wishlist_item` tables for items added more than a configurable
  number of days ago with no non-canceled order line for that exact SKU placed since, and
  dispatches a new `wishlist_abandoned` campaign trigger (`TRIGGER_WISHLIST_ABANDONED`) — the
  gap left between cart and browse abandonment, claimed via a new
  `ordo_wishlist_abandoned_reminder_log` table the same way every other reminder cron here avoids
  double-sends. New "Wishlist Abandonment" section under Stores > Configuration > Ordo
  Automation. See ADR 0059.
- **Email one-click unsubscribe** — `send_email` campaign sends now carry a no-login
  `List-Unsubscribe`/`List-Unsubscribe-Post` header pair (RFC 8058) plus a visible footer link in
  `campaign_generic.html`, pointing at a new `Controller\Email\Unsubscribe` endpoint backed by a
  stateless, signed token (`Model\Email\UnsubscribeTokenManager` — no new table, no DB lookup to
  verify) that calls `ConsentManager::setConsent()` directly. See ADR 0058.
- **Campaign holdout group** — new admin-configurable `holdout_percent` (0-100, default off) on a
  campaign deterministically, randomly withholds that percent of matching customers from every
  action, logging them into `ordo_campaign_outcome_log` with a new `is_holdout` flag
  (`Model\Campaign\HoldoutSelector`, `CampaignOutcomeLogger::logHeldOut()`/`getHoldoutStats()`) so
  their organic conversion rate can be compared against the sent group's — true incremental-lift
  measurement, not just split-variant comparison. See ADR 0057.
- **Referral duplicate-identity signal** — `Observer\RedeemReferralCode` now captures the referred
  customer's registration IP, and `ReferralManager::recordSignup()` flags
  (`ordo_referral.duplicate_ip_flag`) a signup whose IP matches another referred signup already
  recorded under the same referrer — the common self-referral-via-second-account reward-farming
  shape, without a new fraud-scoring engine. Detect and surface, not block: the referral is still
  recorded, flagged on a new read-only "Referrals" admin grid (`ordo/referral/index`) plus a
  dashboard stat card. See ADR 0056.
- **Campaign chain exit condition** — a campaign can now set an optional `exit_conditions` JSON
  field (AND-joined, same `{type, params}` shape as an entry condition) that
  `CampaignDispatcher::resumeScheduledAction()` re-checks on every delayed-step resume; if
  satisfied, the rest of a `delay_minutes` drip is skipped instead of running unconditionally
  regardless of whether the customer already converted. Every pre-existing campaign (no exit
  conditions configured) is unaffected. See ADR 0055.
- **Storefront consent preference center** — a logged-in customer can now see and change their own
  channel (email/SMS/push/WhatsApp/RCS) and topic (promotional/account-updates) consent from REST
  (`GET/PUT /V1/ordo/consent-preferences/mine*`), GraphQL (`ordoConsentPreferences`/
  `setOrdoConsent`/`setOrdoConsentTopic`), or a new "Communication Preferences" storefront account
  page — all three backed by one `Api\ConsentPreferencesManagementInterface`. See ADR 0054.
- **Churn-risk segmentation condition** — new `churn_risk_at_least` condition
  (`Model\Campaign\Condition\ChurnRiskAtLeast`, `Model\ChurnRisk\ChurnRiskCalculator`) generalizes
  `ReorderCycleAtRisk`'s self-relative "drifting from their own baseline" signal to every customer
  with at least 2 orders, not just ones with an already-detected, SKU-specific reorder cycle. See
  ADR 0045.
- **Stalled payment recovery** — new `Cron\SendStalledPaymentReminders` (hourly) reminds a
  registered customer once about an order sitting in Magento's own `pending_payment` state past a
  configurable lead time, with deliberately hedged copy since this module can't tell an abandoned
  online-gateway checkout apart from an offline method awaiting manual confirmation. See ADR 0047.
- **Gamified loyalty milestones** — new `Cron\TagLoyaltyMilestones` tags a customer the moment they
  cross a fixed order-count milestone (1st/5th/10th/25th/50th order) or reach a Silver/Gold loyalty
  tier, reusing the existing `tag_added` trigger and `Has Tag` condition — no new trigger type or
  table. See ADR 0046.
- **Double-sided referral rewards** — new `referral_signed_up` trigger targets the *referred*
  customer the moment their signup is recorded, the mirror image of the existing
  `referral_converted` trigger (which still only targets the referrer once a real purchase
  happens). See ADR 0048.
- **RCS as a messaging channel** — new `send_rcs` campaign action and `ConsentChannel::Rcs`,
  reusing SMS's own Twilio Account SID / API Key credentials through Twilio's RCS Business
  Messaging surface (`Model\Rcs\TwilioRcsSender`) — only a Messaging Service SID config field is
  new. See ADR 0049.
- **CLV and churn risk on Customer 360** — `Customer360SnapshotBuilder` now surfaces
  `ClvCalculator::getProjectedClv()` and `ChurnRiskCalculator::getChurnRiskRatioForCustomer()`
  alongside the existing RFM/order-history stats. See ADR 0050.
- **WhatsApp read-receipt tracking** — `Controller\WhatsApp\Webhook` now writes a
  `MessageLogEvent::TYPE_READ` row for Meta's "seen" receipt instead of dropping it, making
  `message_engaged` usable for WhatsApp sends. See ADR 0051.
- **Churn-risk customers in the sales-rep digest** — new `Cron\TagChurnRiskCustomers` mirrors
  `TagReorderCycleAtRiskCustomers`'s add-then-clear-on-recovery shape, and `SendSalesRepDigest`
  now groups by it too. See ADR 0052.
- **Split-test winner by revenue, not just click-through rate** — new `AbTestDecisionMetric`
  config choice (CTR/conversion rate/revenue, defaults to CTR) for `SplitWinnerCalculator`,
  reading conversion rate/revenue from the existing `CampaignOutcomeLogger::getStats()` data. See
  ADR 0053.

## [1.9.0] - 2026-11-09

### Added

- **Loyalty points program** — a new, ongoing earn/redeem points balance (`ordo_loyalty_points_ledger`),
  distinct from the existing tier-based `Model\LoyaltyTierCalculator`. Customers earn points on
  every order and redeem them for a coupon through a new `Api\LoyaltyPointsManagementInterface`
  service (REST + GraphQL: `ordoLoyaltyPointsBalance`/`redeemOrdoLoyaltyPoints`), reusing the
  existing `Model\CouponGenerator`/cart-price-rule mechanism rather than a new discount system.
  Optional expiry via a daily cron. See ADR 0044.
- **Newsletter signup popup** — a standing, config-driven popup invites an anonymous visitor to
  sign up for the store's newsletter after a configurable delay. Subscribes through Magento's own
  real newsletter subscription and tags the visitor (`newsletter_signup`) so a campaign can react
  via the existing `visitor_tag_added` trigger — no new admin screen, no new trigger type. See
  ADR 0043.
- **Low-stock PDP widget** — new `window.ordoRenderLowStock(sku, containerSelector)` theme
  integration point renders "Only N left in stock" from a real, live stock quantity, once at or
  below a configurable threshold (and always above zero — that's a different message). Same shape
  as the existing social proof widget. See ADR 0042.
- **TikTok ad-audience sync** — new `Model\AdAudience\TikTokSyncClient`, syncing a segment's
  hashed-email list to a TikTok Custom Audience alongside the existing Google Ads/Meta
  integration. No ad-spend eligibility wall found for TikTok (unlike Google Ads Customer
  Match) — the real gate is a discretionary TikTok for Developers app review, now pending. See
  ADR 0041, including two implementation details honestly flagged as not yet verified against a
  real account.
- **GA4 / Meta server-side conversion reporting** — two new campaign actions,
  `send_ga4_event`/`send_meta_conversion_event`, report a real order straight to Google
  Analytics 4's Measurement Protocol or Meta's Conversions API from the server, bypassing ad
  blockers and browser privacy settings that often stop the regular on-page tracking tag from
  ever firing. See ADR 0040.
- **Social proof widget** — new `window.ordoRenderSocialProof(sku, containerSelector)` theme
  integration point renders "N people viewed this today" from a real, live count of today's
  `product_view` events for that SKU, once a configurable minimum is met. See ADR 0039.
- **Customer birthday / registration anniversary campaign trigger** — new `customer_anniversary`
  trigger (`Cron\DispatchCustomerAnniversaryCampaigns`, daily) fires once per calendar year for a
  registered customer whose `customer_dob` or account registration date matches today's
  month+day, picked per campaign via the trigger's own `date_source` field. See ADR 0038.

### Fixed

- **`send_ga4_event`/`send_meta_conversion_event` could leak a live GA4 `api_secret`/Meta
  `access_token` into the application log and the persisted `ordo_message_send_retry.last_error`
  column** — both actions pass their auth secret as a URL query parameter (the only format either
  API accepts it in), and a failed outbound request embedded the full URL, secret included,
  verbatim in the thrown exception's message. Found via a security review of this session's own
  GA4/Meta work. `Model\Http\JsonApiClient::postJson()` now takes an optional list of query-param
  names to redact before building that message; every other caller is unaffected since none of
  them put a secret in the URL itself.

## [1.8.0] - 2026-11-08

### Added

- **GTM dataLayer bridge** — `tracker.js` now optionally mirrors every tracked event
  (`page_view`, `product_view`, `category_view`, `checkout_start`, any custom
  `window.ordoTrack()` call) onto `window.dataLayer` as `{event: "ordo_<type>", ordoEventKey}`,
  gated by its own `tracking > gtm_bridge_enabled` toggle (default off). Lets a store's existing
  GTM container build GA4/Ads/Meta Pixel audiences from Ordo's own event taxonomy without this
  module's own ad-audience sync. Doesn't load GTM itself — see `docs/adr/0036`.
- **Exit-intent campaign trigger** — a new `exit_intent` trigger fires the first time, per page
  load, a visitor's mouse leaves toward the top of the browser window (the usual
  "about-to-close-the-tab" gesture), gated by its own `tracking > exit_intent_enabled` toggle
  (default off). Anonymous-only, same shape as `visitor_tag_added`. Lets a campaign show a
  last-chance offer via the existing "Show Popup" action — no new action type needed. See
  `docs/adr/0037`.

### Fixed

- **`Model\WhatsApp\WhatsAppSender`/`WhatsAppTemplateClient` were pinned to Meta Graph API `v20.0`**,
  which Meta deprecated and removed on 2026-09-24 — found while planning real-account verification
  for `send_whatsapp`/WhatsApp templates (`ROADMAP.md`'s "Test coverage" section). Meta's own
  versioning policy defaults an expired version's calls to the next-oldest still-usable version
  rather than erroring outright, so this was a silent drift bug, not an outright outage. Bumped to
  the current `v26.0`.
- **The Email Template Drafts "Start a new draft" dropdown had no label at all** — a screen
  reader had no way to tell what the `<select>` was for (WCAG 2 input-without-label), and sighted
  users got no visible indication either. Added a real, visible `<label for>` instead of a
  screen-reader-only one, since the latter wouldn't have helped sighted users at all.

## [1.7.0] - 2026-11-08

### Added

- **GraphQL storefront API, Phase 1 — core tracking** — `ordoTrackerPoll`, `trackOrdoEvent`,
  `dismissOrdoNotification`, `submitOrdoSurveyResponse`, so a headless/PWA Studio storefront can
  track on-site behavior and read/act on popups/notifications/surveys without any
  server-rendered Magento page. Thin GraphQL wrappers over the exact same service classes
  `Controller\Track\*` already calls — no logic duplicated. See `docs/adr/0032`.
- **GraphQL storefront API, Phase 2 — My Offers** — `ordoOffers`, `extendOrdoOffer`,
  `ordoCreditLimit`, so a headless/PWA Studio storefront can list/extend offers and read
  credit-limit status without a server-rendered page or REST client. `extendOrdoOffer` and
  `ordoCreditLimit` are thin wrappers over the same `Api\OfferManagementInterface`/
  `Api\CreditLimitManagementInterface` services the existing REST routes already call. See
  `docs/adr/0033`.
- **GraphQL storefront API, Phase 3 — price-watch & push subscriptions** —
  `registerOrdoPriceWatch`/`unregisterOrdoPriceWatch`, `registerOrdoPushSubscription`/
  `unregisterOrdoPushSubscription`, closing out every phase of the GraphQL storefront API plan.
  Thin wrappers over the existing `PriceWatchSubscriptionManager`/`PushSubscriptionManager`
  services. See `docs/adr/0034`.

### Fixed

- **`Model\AdAudience\GoogleAdsSyncClient` migrated from the Google Ads API to the Data Manager
  API** — attempting to verify ad-audience sync against a real account found the old integration
  target (`OfflineUserDataJobService`) now fails outright for any Google Cloud project without
  Customer Match API history in a 2025-2026 grandfathering window, version bump or not. Three
  further, independent real bugs fixed along the way: a long-sunset REST API version, a dead
  partial-failure check (`enablePartialFailure` was never set), and a long-running `:run` operation
  that was fired and forgotten, with `Cron\SyncAdAudiences` recording success the instant the job
  was merely *accepted* rather than actually completed. See `docs/adr/0035`.

## [1.6.0] - 2026-11-07

### Added

- **Coupon → campaign attribution** — a new `ordo_coupon_campaign_log` table (keyed by
  `coupon_id`, populated by `CouponGenerator::generate()`'s new optional `campaignId` param from
  `context['campaign_id']`) records which campaign, if any, generated a given coupon code, with a
  new `coupon_campaign_name` column surfaced on the revenue/channel analytics report — see
  `docs/adr/0028`.
- **A new, composable `customer_inactive` campaign trigger** — unlike the existing, single
  fixed-threshold win-back email (`Cron\TagInactiveCustomers`/`SendWinBackEmails`), this is a real
  Flow-canvas trigger with its own per-trigger `days` field, so a store can build several
  differently-shaped win-back campaigns at different inactivity windows. Dispatched nightly by
  `Cron\DispatchCustomerInactiveCampaigns` — see `docs/adr/0030`.
- **Purchase funnel / drop-off report** — a new daily, per-stage distinct-customer funnel
  (product view → cart add → checkout start → completed order), scoped consistently to
  registered customers across every stage so the drop-off percentages between stages stay
  meaningful. Kept current by `Cron\CalculateFunnelMetrics` — see `docs/adr/0031`.
- **Cohort retention can now be narrowed by acquisition campaign** — an optional
  `acquisition_campaign_id` filter on `ordo/cohortretention/index` rebuilds the whole collection
  pipeline (not a post-hoc row filter) to only the customers whose first order is attributed to
  that campaign, via the existing `ordo_campaign_attribution` table — see `docs/adr/0029`.

### Changed

- **The `Promotional` consent topic now defaults to opt-in, not opt-out** — a customer with no
  explicit `ordo_customer_consent_topic` row is no longer treated as consented for marketing
  sends (win-back, abandoned cart, offer expiry, and any admin-built campaign send whose topic is
  `Promotional` or unset). `AccountUpdates` is unchanged. This silently stops those sends for
  every existing customer until an admin explicitly opts them back in via the GDPR/Consent
  screen — see `docs/adr/0027`.

### Fixed

- **`CampaignSaveProcessor`/`SegmentSaveProcessor`/`RfmCalculator` now wrap their multi-statement
  save/rebuild sequences in a DB transaction** — a failure partway through could previously leave
  a campaign/segment partially saved, or the RFM score table empty/half-rebuilt.
- **Closed a DNS-rebinding gap in the RSS content-block fetcher's SSRF check** — a feed hostname
  is now resolved once, every candidate address validated, and the real connection pinned to that
  validated address, instead of trusting a second, independent DNS lookup at request time.
- **A campaign still enabled for `order_placed`/`referral_converted` could credit an order with
  "converting" itself, every time, not just on rare timing** — `DispatchOrderPlacedCampaigns`/
  `DispatchReferralConvertedCampaigns` published the triggering order's id into the dispatch
  context from `sales_order_place_after`, where a fresh order's `entity_id` is genuinely
  unpopulated for every normal checkout (the same trap `RecordCampaignOutcome`/
  `RecordTriggerOutcome` were already moved off of) — `(int) null` silently became `0`, so
  `CampaignOutcomeLogger::logSent()`'s self-exclusion never matched a real order id and
  `markActed()` could mark a row as converted by the very order whose own dispatch sent it. Both
  observers moved to `sales_order_save_after`; `ordo_campaign_outcome_log` now also records which
  order's dispatch produced each send (`trigger_order_id`) as a second, independent guard in
  `markActed()`.

## [1.5.1] - 2026-11-07

### Fixed

- **Segment edit page's "Add Tag" bulk action silently applied to nobody** —
  `Controller\Adminhtml\Segment\BulkAction` queued the action in the single-tag shape
  (`{"tag": ...}`) `AddTag` used before 1.5.0's tag-chip-editor refactor; `AddTag::execute()` has
  read a `tags` array ever since, so every real "Add Tag" bulk action click since 1.5.0 queued
  and reported success without ever writing a tag. `BulkAction` now builds `{"tags": [...]}`;
  verified end-to-end against a real database.
- 25 MFTF test files still referenced the pre-1.5.0 single-tag `add_tag`/`tag`/`visitor_tag`
  field shape (`fields: {tag: ...}` instead of `{tags: '[...]'}`), explaining the
  `No ordo_customer_tag row found`/MailHog-assertion failures across several scheduled MFTF runs
  since 1.5.0 — brought back in sync with the real field name. No module behavior change.
- Two unrelated MFTF-only timing/action issues surfaced by the same runs: `<fillField>` used on
  two native `<select>` fields (`category_id`/`rule_id`) instead of `<selectOption>`, and several
  segment condition tests filled the dynamically-shown `tags` field before waiting for it to
  become visible.

## [1.5.0] - 2026-11-06

### Added

- **Per-topic consent granularity** (ROADMAP.md, GDPR follow-up) — new `Model\ConsentTopic`
  (Promotional, AccountUpdates) and a second, orthogonal opt-out register
  (`ordo_customer_consent_topic`), additive to the existing per-channel one —
  `ConsentManager::hasTopicConsent()` is true only when both agree, so every existing
  `hasConsent()` call site keeps working unchanged. The four `send_*` campaign actions gained an
  optional `topic` param (defaults to Promotional), and the five existing reminder
  crons/senders were switched onto the new topic-aware check (win-back/abandoned-cart/
  offer-expiry → Promotional; credit-limit/reorder-reminders → Account & Order Updates), so a
  customer who opts out of promotions still gets their credit-limit alerts. Managed from a new
  "Topic preferences" card on the existing admin GDPR screen. See `docs/adr/0026`.

### Changed

- **Condition/action UI field metadata unified behind `getParamFields()`** — `ConditionInterface`/
  `ActionInterface` now declare `getParamFields()`, implemented by every condition/action class,
  replacing three independently hand-maintained field lists (`CampaignSaveProcessor`,
  `SegmentSaveProcessor`, and the campaign Flow canvas) that had already drifted out of sync with
  each other. As a side effect, 9 condition/action types that silently had no dedicated canvas
  field before (`clv_at_least`, `purchased_sku`, `purchased_category`, the three percentile
  conditions, `notify`, `nps_survey`, `add_product_recommendations`) now render one.
- **`SegmentMemberResolver`'s 19-arm type switch replaced with `ConditionPool` dispatch** — each
  resolvable condition type now implements `resolveCustomerIds()` on its own class instead of a
  private method on the resolver; the RFM/reorder-cycle batch-snapshot cache moved with it onto
  the calculator classes themselves, so a multi-segment batch resolve still only queries the
  whole customer base once per calculator, not once per condition.
- Deduplicated the `getEntityId()`/`getName()`/`isEnabled()` boilerplate repeated across ~13
  model classes into two shared traits.

### Fixed

- **IDOR on free-gift carts** — an authenticated customer could pass an arbitrary `cartId`
  belonging to an unrelated, orphaned guest quote and the ownership check no-opped; now holds
  every authenticated caller to a strict match, while genuinely anonymous (guest-checkout)
  callers are still waved through unconditionally, unchanged.
- **Twilio webhook signature verification failed open** when no Auth Token was configured yet —
  `Controller\Sms\Reply`/`StatusCallback` now reject outright (403) before ever constructing the
  signature validator.
- **Push-subscription unregister had no ownership check** — any caller could unregister any
  endpoint; now requires the caller's own resolved identity to match the subscription, like every
  sibling `Track` endpoint already does.

## [1.4.0] - 2026-11-06

### Added

- **Curated campaign template library** (ROADMAP.md "Candidate new features") — new
  `Model\Campaign\TemplateLibrary` with 3 ready-to-use starting points (Welcome Series, Cart
  Abandonment Follow-up, VIP Upsell), a gallery page (`Controller/Adminhtml/Campaign/Library.php`,
  reachable from the campaign grid's new "Browse Template Library" button) that hands a chosen
  template's payload straight to the existing `CampaignImporter::import()`. Every imported
  template starts `enabled: false` so the admin can review/fill in merchant-specific fields
  (`rule_id`, email copy) before anything sends. Win-back was deliberately not included — it's
  not buildable with the engine's current primitives, see `docs/adr/0020`.
- **Email template drafts** — new `Model\EmailTemplateDraft` lets an admin edit a Magento email
  template's subject/content/styles as a separate draft, without touching the live row
  `send_email` reads, then publish it when ready. Publish saves through the real core
  `Magento\Email\Model\ResourceModel\Template`, the same trick `EmailTemplateVersion\MassRestore`
  already uses, so it gets a free pre-publish snapshot via the existing versioning plugin. See
  `docs/adr/0021`.
- **Czech (`cs_CZ`) added as a supported locale** — real pre-adoption interest (GitHub issue #261,
  a Czech company) prompted adding it alongside the other machine-translated locales.
- **WhatsApp template placeholder legend** (ROADMAP.md "Admin UX") — new optional
  `placeholder_legend` field on the WhatsApp Template form documenting what `{{1}}`, `{{2}}`, ...
  mean for that template; surfaced automatically in the `send_whatsapp` campaign action's own
  template picker (`Model\Config\Source\WhatsAppTemplateOptions`) so configuring the action
  never depends on remembering what the template's author meant.
- **Responsive breakpoints for `segment-form.css`/`free-gift-offer-form.css`** (ROADMAP.md
  "Admin UX") — a new `@media (max-width: 1024px)` block in each trims the relevant flex-wrap
  columns' `flex-basis` values proportionally, so more columns still fit on one line before
  wrapping on a tablet-width screen. `campaign-form.css`/`whatsapp-template-form.css` have no
  multi-column layout at all, so there was nothing to add a breakpoint to for those two.
- **`order_canceled` trigger** (analytics/reporting-gap roadmap ideas, issue #261) — new
  `Observer\DispatchOrderCanceledCampaigns` on Magento core's own `order_cancel_after` event
  (covers the admin "Cancel" button, the REST/SOAP cancel API, and this module's own
  `OrderApprovalManagement::rejectByToken()`), publishing the same context shape `order_placed`
  already uses so existing templates and `send_email`/`generate_coupon` actions work unchanged —
  enables a "sorry to see you go, here's a discount" recovery campaign off a real cancellation,
  which nothing could react to before.
- **Product performance report** (`ordo/productperformance/index`) — per-SKU views, purchases, and
  a store-wide abandon rate. Purchases are a live join (`sales_order_item` is never pruned); views
  are materialized incrementally by new `Cron\CalculateProductPerformance` (a `FlagManager`
  watermark, not a full rescan) since `ordo_visitor_event` is pruned after ~7 days — a live join
  there would have silently redefined "views" as "last week" while purchases stayed all-time,
  skewing abandon rate worse every day. Abandon rate is store-wide, not a per-visitor funnel —
  confirmed infeasible, not just harder: no `visitor_id` column exists on `sales_order` anywhere.
  See `docs/adr/0015`.
- **`message_engaged` condition** (opened/clicked an earlier campaign) — new
  `Model\Campaign\Condition\MessageEngaged`, usable from both the campaign Drawflow canvas and the
  segment editor, reusing the SendGrid Event Webhook engagement data an earlier commit (`32a2955`)
  already captured but nothing could read as a targeting condition. See `docs/adr/0016`.
- **Revenue/channel analytics report** (`ordo/revenueanalytics/index`, last of the five
  analytics/reporting-gap roadmap items from issue #261) — one row per order: revenue, coupon
  code, the campaign credited with the conversion (deduped to one campaign per order — a naive
  join would double-count, since `markActed()` can credit one order to more than one campaign),
  billing country/city, and new-vs-returning. Device and coupon-to-campaign attribution are known,
  documented gaps (`docs/adr/0017`), not silently faked.
- **`Cron\PruneMessageLog`** — `ordo_message_log`/`ordo_message_log_event` had no retention cron at
  all (flagged as a gap while building `message_engaged` above), so send/engagement history
  accumulated forever. Mirrors `PruneVisitorEvents`'s shape, default 180-day retention (longer than
  visitor events' 7 days, since this is a reporting record, not a raw tracking pixel); event rows
  cascade-delete automatically via their own FK. New config comment warns against setting the
  retention below a `message_engaged` condition's own `within_days`.
- **Multi-select tag chip editor with ANY/ALL match mode** — `Has Tag`/`Visitor Has Tag`/`add_tag`'s
  tag field was plain free text with no autocomplete, easy to typo a tag that silently matched
  nothing. Now a removable-chip editor with live autocomplete and free entry for a new tag, plus a
  per-condition "has ANY of these tags"/"has ALL of these tags" toggle. `HasTag` migrated onto
  `BulkResolvableConditionInterface`. Caught and fixed two real `Magento\Framework\DB\Select` API
  bugs and a real saved-tags-don't-reload-on-edit bug along the way, confirmed against real data,
  not just reasoned about. See `docs/adr/0018`.
- **Cross-campaign comparison and cohort retention reports** (`ordo/campaigncomparison/index`,
  `ordo/cohortretention/index`) — the former ranks campaigns against each other (sent/converted/
  conversion rate, revenue from the already-deduplicated `ordo_campaign_attribution`, average CLV
  of converted customers); the latter groups registered customers by first-order calendar month
  and tracks repeat-purchase rate by cohort month. Neither needed a new table or cron — both are
  live SQL over tables this module already writes. See `docs/adr/0023`.
- **Automated anomaly/insight alerts** — new `Cron\DetectAnomalies` flags a campaign's revenue
  dropping vs. its own trailing 7-day baseline, or a campaign's conversion rate deviating from its
  peers' average. Scoped to per-campaign anomalies, not per-channel, since channel isn't tracked at
  the campaign-outcome/attribution level (the same gap `docs/adr/0017` already flagged). New
  read-only `ordo/anomalyalert/index` grid, a dashboard stat card, and five `Helper\Config`
  thresholds so a real merchant can retune them once they have production data. See `docs/adr/0025`.

### Changed

- **Condition-type dropdown grouped into categories** — the segment editor's flat ~20-item
  condition picker is now 4 `<optgroup>`s (Tags & Behavior, Order & Purchase History, Score &
  Engagement, Segments), via `TypeLabels::conditionCategory()`/`conditionCategoryOrder()` and
  Magento_Ui's native optgroup binding shape — no new JS/UI component needed.
- **Product feeds walk the catalog once per store, not once per format** — `Cron\RefreshProductFeed`
  and the admin "Refresh Now" action each used to walk the whole catalog once per (format, store)
  pair even though every registered format scopes the catalog identically. New
  `Model\ProductFeed\ProductFeedRefresher` walks it once per store and offers each product to every
  enabled generator, cutting DB load/product hydration to a third of what it was with all three
  formats enabled, while keeping the same per-format failure isolation. See `docs/adr/0022`.
- **The three storefront poll endpoints merged into one** — `Controller\Track\{Popup,Notification,
  Survey}` (each its own `startPolling()` loop in `tracker.js`, each a full Magento bootstrap) are
  replaced by a single `Controller\Track\Poll` (`GET /ordo/track/poll`) returning all three
  concerns in one JSON body, gated by one `data-poll-enabled`/`data-poll-interval` pair instead of
  six attributes. Each concern keeps its exact pre-merge semantics. No deprecated alias for the old
  three routes — this module has no public production install yet, so the breaking change is
  cheap. See `docs/adr/0024`.

### Fixed

- **188 user-facing strings across the module had never been translated in any non-English
  locale** — found via a dedicated audit after a direct user report ("widziałem ich sporo" —
  "I saw quite a few"). By far the largest gap: 147 of `etc/adminhtml/system.xml`'s config field
  labels/help text (the entire Stores → Configuration → Ordo Automation section fell back to raw
  English in every locale). The rest: 18 `etc/acl.xml` resource titles, 4 `etc/widget.xml`
  strings, grid column headers and form field labels/notices across several `ui_component` XMLs,
  and 9 PHP/.phtml page titles and dashboard card strings. All were already correctly wrapped in
  `__()`/`translate="true"` — the gap was purely missing CSV rows. 187 deduplicated phrases added
  to all 12 locale CSVs (2,244 new translation cells).
- **Grid actions column URLs used `*/*/` wildcards instead of fully-qualified routes** —
  `Ui\Component\Listing\Column\EmailTemplateDraftActions`'s Edit/Publish/Delete links 404'd,
  because a wildcard resolves against the grid's own AJAX data-source request, not the page the
  grid is displayed on.
- **Every entity's edit-form "Delete" button (and the new Publish button) 404'd when clicked** —
  the shared `Block\Adminhtml\Shared\Edit\DeleteButton` called `deleteConfirm()` with only 2
  arguments, which navigates via a plain GET; every `Delete`/`Publish` controller in this module
  implements `HttpPostActionInterface` only, so that GET was rejected before ever dispatching.
  This means the edit-form Delete button had likely never worked for *any* entity when clicked
  from the entity's own edit page (only the grid's row-action Delete, a correct AJAX POST, ever
  worked). Fixed at the shared class, and in `WhatsAppTemplate\Edit\SubmitForReviewButton`/
  `RefreshStatusButton`, which had the identical bug — verified in a real browser that both now
  reach their controllers instead of 404ing.
- **29 i18n CSV rows had `\n` line endings instead of this repo's `\r\n`** — a mixed-line-ending
  slip from the email template drafts work, normalized back across all locale files.
- **`CampaignSaveProcessor`/`SegmentSaveProcessor` leaked unrelated dedicated-field values into a
  row's saved params** (ROADMAP.md "Candidate new features") — `normalizeRowParams()` used to
  merge every dedicated form field across every type, not just the ones the row's own type
  reads, because Magento_Ui's dynamicRows always posts every field regardless of switcherConfig
  visibility; fixed with a `type => [relevant fields]` lookup verified against every real
  condition/action class's own params reads. **Found a second, more serious bug this way**:
  `send_whatsapp`'s `template_id`/`params` and `send_push`'s `title`/`url` were missing from the
  old flat field list entirely, so those actions configured via the Flow canvas (which renders
  only dedicated-field inputs for a type with `getFieldsConfig()` descriptors, no `params_json`
  fallback) silently never saved their template/title/url at all. Both fixed together; verified
  against the real running admin, not just unit tests.
- **`match_mode`'s `sortOrder="15.5"` in `ordo_campaign_form.xml`/`ordo_segment_form.xml` broke
  every page rendering that ui_component** — `Magento_Ui`'s `sortOrder` attribute is `xs:integer`,
  so a fresh CI install's XSD validation 500'd on `campaign/new`/`segment/new` entirely (silent in
  this sandbox, where a stale cached merge masked it). Introduced in the tag-match-mode commit,
  only caught by the scheduled MFTF suite (`gh run view 42007849068`), which had been failing for
  this reason since. Fixed to `sortOrder="16"`, tied with the existing `amount` field — harmless,
  same as the several other intentional ties in the same field list (mutually-exclusive condition
  types never render at once). Verified the real admin loads both pages clean (no XSD error in
  `var/log/system.log`) after a full `setup:di:compile`/cache:flush, not just a partial refresh.
- **Five free-text fields referencing real data had no autocomplete/select** (ROADMAP.md
  "Candidate new features") — `event_key` (`event_occurred` condition) now shares the `sku`
  field's autocomplete; `rule_id` (`generate_coupon`, content block) and `template` (`send_email`)
  are now selects backed by two new sources, `Model\Config\Source\CartPriceRuleOptions` and
  `Model\Config\Source\EmailTemplateOptions`; `category_id` (content block) and
  `fallback_whatsapp_template_id` (`etc/adminhtml/system.xml`) now reuse the module's existing
  `Category`/`WhatsAppTemplateOptions` sources instead of plain text/digit inputs.

- **`campaign-flow-editor.js` and `Model\Campaign\TypeLabels` had no i18n at all** — all 33
  hardcoded JS strings plus 2 in `tag-chip-editor.js` wrapped in `__()`/`$t()`, and the much
  bigger pre-existing gap this exposed: every condition/action type label and condition-category
  group name (33 labels + 5 categories, including `clv_at_least` and `send_webhook`, which had no
  label at all in any language) had never been translated. 73 new phrase keys added across all 11
  translated locale CSVs. See `docs/adr/0019`.
- **`ordo_campaign_importform_index.xml`/`ordo_segment_importform_index.xml` had the wrong layout
  handle filename** — an extra, incorrect `_index` suffix no other single-action layout file in
  this module has, meaning the "Import Campaign"/"Import Segment" pages' own upload form had never
  actually rendered through the real admin UI since they shipped. Found while building the
  template library's own gallery page the same (wrong) way. Both renamed to the correct
  `ordo_campaign_importform.xml`/`ordo_segment_importform.xml`.
- **`.ordo-tag-chip-input` had no real styling** — fell back to stark browser-default input
  chrome; now matches the border/padding/radius of its sibling admin fields.
- **Three real admin UX bugs found clicking through the admin**, each confirmed against a real
  screenshot before fixing: the dashboard setup-wizard banner's background fell back to a
  saturated indigo meant for buttons/badges (its real CSS variable was always defined, so the
  intended light-lavender fallback never applied), making the dark title/body text unreadable;
  the segment editor's `event_only_warning` note rendered as a truncating single-line `<input>`
  instead of showing its full two-sentence text; and `segment_id`/`campaign_id` selects with zero
  saved segments/campaigns yet rendered as an unlabeled, unusably tiny empty box, now captioned
  "-- Please Select --".
- **Two more real bugs found while fixing the three above** — the setup-wizard banner's own "Open
  Setup Guide" button rendered fully transparent (its CSS color-token aliases were scoped to a
  wrapper the banner isn't a descendant of, so every `var(--ordo-primary)`-style reference inside
  it silently resolved to nothing; rescoped to `:root`), and `event_only_warning`'s textarea fix
  was swapped for this form's existing tooltip mechanism instead (a permanently-visible block was
  too much real estate for what's genuinely just a caveat).
- **`event_only_warning`'s tooltip collided with the strip above it** — a z-index bump alone didn't
  fix it (confirmed via `elementFromPoint()` at the overlap pixel); opened the tooltip downward
  instead of Magento's default upward placement, since there's open space below the row and
  nothing below it to collide with.
- **Missing delete button on campaign/segment Conditions rows** (ROADMAP.md "Admin UX") — adding a
  condition was possible but removing one wasn't, short of discarding the whole campaign/segment.
  Adding the button alone wasn't enough: `segment-form.css`'s `td:last-child` rule (meant to pin it
  to the row's right edge) matched a different field's `<td>` in this ~24-field, switcher-driven
  row, since DOM child order there isn't tied to declaration order or `sortOrder` — the button
  rendered correctly but a sibling field's column silently ate every click on top of it. Fixed by
  matching `td:has(.action-delete)` instead, which doesn't depend on DOM order.

## [1.3.0] - 2026-11-04

Closes out GitHub issue #261's multi-store/multi-website gap list (see `ROADMAP.md` item 5 and
`docs/adr/0013`/`0014`).

### Added

- **Website-scoping for campaigns, segments, and score rules** (issue #261, ROADMAP item 5) — each
  can now be optionally restricted to one or more websites on a multi-website install via a new
  admin multiselect field; leaving it empty keeps the existing behavior (matches customers on
  every website), so upgrading installs are unaffected. See `docs/adr/0014` for the design
  (plain per-entity linking tables, not Magento core's EntityManager pattern).

### Fixed

- **Customer-facing sends used the wrong store on multi-store installs** (issue #261) — every
  campaign action and reminder cron resolved `StoreManagerInterface::getStore()` with no
  argument (Magento's ambient "current store", arbitrary in a cron/CLI context) instead of the
  recipient customer's own store, producing the wrong template locale/sender/store-scoped
  config. New `Model\CustomerStoreResolver` resolves it correctly everywhere a customer email/SMS
  is sent. See `docs/adr/0013`.
- **Revenue/RFM figures summed the wrong currency column** (issue #261) — `CampaignOutcomeLogger`'s
  revenue stat and `RfmCalculator`'s monetary figures summed order-currency `grand_total`, mixing
  unrelated currencies on a multi-currency install. Both now sum `base_grand_total`, matching how
  `CreditLimitCalculator` already handled this for used-credit totals.
- **A customer's own next order could permanently lose its campaign-conversion credit** — if the
  async campaign dispatch hadn't logged its "sent" row yet by the time the customer's order saved,
  the conversion was never retroactively attributed. `CampaignOutcomeLogger::logSent()` now checks
  for an already-placed later order at write time and credits it immediately, with zero added
  steady-state cost (see `docs/adr/0012`).

## [1.2.1] - 2026-10-22

Verified before tagging: full unit suite green (2796 tests), `phpstan analyse` (level max) clean,
`cs-check`/`phpcs-check`/`rector-check` clean.

### Added (Marketplace submission tooling)

- **`docs/marketplace/build-submission-zip.sh` now also excludes `.gitignore`/`.gitattributes`**
  from the packaged zip — Adobe's technical review rejects a submission containing either
  ("Deprecated File found"), found only by an actual failed submission, not documented on the
  public guidelines pages.

### Fixed

- **`SendAbandonedCartReminders` double-send race** — the cron claimed its "already sent" log row
  via a plain `insert()` instead of `ReminderLogStore::claim()`, so two overlapping cron runs
  (a slow tick plus the next scheduled one, or a manual `cron:run` alongside the scheduler) could
  both pass the eligibility check and both send the same recovery email. New
  `ReminderLogStore::claimUnderLimit()` generalizes `claim()` for a cap greater than one send ever
  (this cron's configurable "max reminders per quote").
- **`PriceWatchSubscriptionManager::attributeVisitorToCustomer()` could break customer login** —
  attributing an anonymous price-watch row to a customer who already watched the same
  product/type under their own account (registered in an earlier logged-in session) hit the
  table's `(customer_id, product_id, watch_type)` unique constraint, and the resulting
  `AlreadyExistsException` propagated uncaught through the `customer_login` event — a correct
  password failed to log the customer in. Now checks for the existing row first and drops the
  now-redundant anonymous one, with the exception still caught as a race fallback.
- **DNS-rebinding window in `PushSender`** — `PushEndpointValidator` and curl's own HTTP request
  resolved a push endpoint's hostname independently, so a hostname with a short-TTL DNS record
  could validate as public and then have curl connect to a private/internal address moments
  later, defeating the SSRF check the code already claimed to provide. The connection is now
  pinned to the validator's own resolved IP via `CURLOPT_RESOLVE`.

## [1.2.0] - 2026-10-22

<!-- markdownlint-disable MD024 -->
<!-- This entry bundles several internal iterations into one release, so it legitimately repeats
     "### Fixed"/"### Changed" within itself (see .markdownlint-cli2.yaml's own MD024 comment). -->

Tagged without this entry at the time (a gap in the usual "cut the CHANGELOG entry before
tagging" step); backfilled here from the commits actually included (`1.1.0..1.2.0`) once noticed
while preparing 1.2.1.

### Changed (licensing)

- **License switched from MIT to OSL-3.0** (ROADMAP.md "Adobe Commerce Marketplace listing" item
  1) — Adobe's Extension Quality Program technical review requires extensions built on Magento
  Open Source code to be licensed under the Open Software License v. 3.0, with credit to Adobe,
  Inc. `LICENSE` now carries the full OSL-3.0 text plus that credit; `composer.json`'s `license`
  field is `OSL-3.0`; `README.md`/`README.pl.md` updated to match. No installed user base yet
  (module never publicly released), so no backward-compatibility concern.

### Added (Marketplace submission tooling)

- **`docs/marketplace/build-submission-zip.sh`** (ROADMAP.md item 6) — builds the zip for Adobe
  Commerce Marketplace technical review from a tagged commit via `git archive`, excluding
  `.github/` and `docs/marketplace/` itself on top of `.gitattributes`' existing export-ignore
  list. Stamps a `version` into the packaged `composer.json` only (never the tracked file, which
  deliberately carries none — versioning is by git tag) since Adobe's review statically checks
  for `name`/`type`/`version` with no VCS to derive one from.
- **`docs/marketplace/LISTING-CONTENT.md` + `assets/icon.svg`/`icon-512.png`/`icon-240.png` +
  `screenshots/01-campaign-builder.jpg`/`02-trigger-condition-action.jpg`** (ROADMAP.md item 8) —
  the Marketplace listing's title, category, short/long description, version compatibility, icon
  (reuses the README hero/admin menu mark, no Adobe/Magento branding per Adobe's content rule,
  240×240 per the actual submission form's requirement), and the two required gallery
  screenshots, captured live from the Flow canvas rather than mocked up.

### Fixed

- **Three registered segment condition types matched nobody at the set level** —
  `clv_at_least`, `loyalty_tier_at_least` and `nps_score_at_least` were in the ConditionPool (so
  per-customer SegmentMatcher evaluation worked) but fell into `SegmentMemberResolver`'s `default:`
  arm and silently resolved to an empty set. Fixed at the mechanism level, not with three more
  switch arms: new `Api\Campaign\BulkResolvableConditionInterface` lets a pool condition opt into
  set-level resolution, the resolver's default arm delegates to the pool, and the three conditions
  implement it (CLV via the precomputed `getClvScores()` snapshot, loyalty tier via the score-table
  threshold query with a correct Bronze floor covering unscored customers, NPS via a latest-
  answered-response self-join). A pool condition without the interface still fails closed with a
  logged error.
- **Price-drop/back-in-stock scan starvation** — `AbstractPriceWatchScanCron` re-scanned the same
  first 200 `notified_at IS NULL` rows every tick (rewriting their snapshots) while watches past
  #200 were never scanned. New `last_scanned_at` rotating cursor orders the scan, unchanged
  snapshots skip the write, and the claim is now a conditional UPDATE checked for affected rows.
- **Double-send safety in four crons** — `ScanReviewRequestDue`/`SendBrowseAbandonmentReminders`
  inserted their "sent" log rows unconditionally and `AbstractPriceWatchScanCron`/
  `SendAbandonedCartFallbackReminders` claimed via unconditional UPDATEs, so two overlapping runs
  could both dispatch. All four now claim conditionally (ReminderLogStore::claim() /
  affected-rows-checked UPDATE) before sending.
- **Product feeds rendered placeholder images** — `CatalogFeedProductFetcher` never selected the
  `image` attribute, so every Google/Meta/AI-agent feed item's image URL resolved to the
  placeholder; also preloads url_rewrites (`addUrlRewrite()`) instead of one lookup per product.
- **"Minimum orders to detect a pattern" admin setting was ignored** — `Cron\CalculateReorderCycle`
  used a hardcoded constant; it now reads `Config::getReorderMinOrders()` (clamped to >= 2).
- **Inbound webhook dispatched campaigns synchronously on the HTTP thread** —
  `Controller\Webhook\Receive` now publishes to the queue like every observer-fed trigger
  (ADR 0001); the "ok" response means "accepted and queued".
- **Keyless `page_view` events published a useless aggregation message per page view** —
  `VisitorEventLogger` only publishes when the event has an `event_key`, since the aggregator
  ignores keyless rows by design.
- **`ordo_message_log` had no index for its three per-customer readers** — new
  (`customer_id`, `sent_at`) and `to_address` indexes; FrequencyCapManager (every send),
  SendTimeOptimizer and AttributionCalculator were full-scanning the module's fastest-growing
  table.

### Changed

- **Whole-module simplification pass** (reuse/efficiency/altitude review, net ~-2400 lines) — the
  bigger moves, each behavior-preserving unless noted above:
  - The three persisted-retry stacks (campaign action / message send / push send) share one
    skeleton: `Cron\AbstractRetryFailedCron`, claim/due-filter traits, one `Retry\RetryBackoff`
    (ADR 0010). Tables and queues stay separate per ADRs 0003/0004.
  - 32 admin edit-form button classes collapsed into 4 parametrized `Block\Adminhtml\Shared\Edit`
    classes wired as this module's first virtualTypes (ADR 0009), and 11 empty `Grid\Collection`
    subclasses collapsed into virtualTypes of SearchResult the same way. The 5 copy-pasted
    resource audit plugins share one `Plugin\Shared\AbstractResourceAuditPlugin` base instead —
    a virtualType was tried first (same shape as the buttons) but failed
    `setup:di:compile` (caught while preparing the Varnish/production-mode MFTF run, ROADMAP.md
    Marketplace item 5): a `<plugin type="...">` reference is statically resolved by Magento's
    plugin-list compiler, which never resolves a virtualType there, unlike a ui_component
    button's `class` attribute (resolved via `ObjectManager::create()` at runtime) — confirmed
    against Magento core, zero of its own 517 plugin declarations reference a virtualType.
  - Five MassDelete controllers and WhatsAppTemplate\Delete adopted the existing shared
    mass-action/delete traits; Offer/Referral frontend abstracts merged into
    `Controller\AbstractCustomerAccountAction`.
  - `ReminderEmailSender::send()` grew optional store + Message-ID parameters (and a try/finally
    so a failed send can't leave inline translation suspended) and replaced the four hand-rolled
    copies in HoldOrderForApproval, EscalateStalePendingApprovals, SendWelcomeEmail and
    SendAbandonedCartReminders; approve/reject URL building centralized in
    `OrderApprovalManagement::buildDecisionLinks()`.
  - Visitor-identity plumbing deduplicated: shared `VisitorTargetFilterTrait` for the
    Notification/PendingPopup/SurveyPrompt collections, `VisitorIdentityFieldsTrait::belongsTo()`,
    Track controllers routed through `VisitorIdentityResolver`, and the Popup/Survey
    claim-on-hand-out loop extracted to `Model\Track\DeliveryClaimer`.
  - `CampaignDispatcher`: one shared `runCampaign()` for the dispatch and scheduled-trigger paths,
    params normalized once at the decode boundary (`Model\ParamsMap`, deleting three private
    `asStringKeyedArray()` copies), and the scheduled-resume path memoizes its three per-campaign
    lookups per cron run (a 10k-row backlog cost ~30k duplicate queries).
  - `SegmentBulkActionConsumer` runs actions through the ActionPool registry instead of its own
    inline `match`; `SegmentMemberResolver` gained `beginBatch()`/`endBatch()` so the 15-minute
    recalculation cron (and the RFM grid column) computes one RFM snapshot per run instead of one
    per segment; `RfmCalculator` whole-base scans use keyset pagination instead of quadratic
    LIMIT/OFFSET over a GROUP BY.
  - `AttributionCalculator` processes only not-yet-attributed orders, newest first, with batched
    inserts (ADR 0011) — the hourly run previously redid the same oldest 1000 orders forever.
  - `VisitorAggregator` reads existing tags once per aggregation and diffs in PHP instead of a
    `hasTag()` SELECT per over-threshold row per event.
  - `tracker.js`: the popup/notification/survey poll trio and close-button builders deduplicated
    into shared helpers, polling skips ticks while `document.hidden` (first JS test coverage for
    the file: 14 new cases).
  - Smaller dedups: `Model\RateLimit\CacheWindowCounter` behind both inbound rate limiters,
    `Model\ContextJsonFieldTrait` for the three context-persisting rows,
    `JsonApiClient::getJson()` adopted by `WhatsAppTemplateClient`, `Flow` reuses the four
    `Config\Source` option classes, CLV formula deduplicated behind `projectClv()` with
    test-only public methods deleted, reorder-cycle upserts batched via `insertOnDuplicate`.
  - `TrimExcessFreeGifts` collapses its COUNT+SELECT pair into one SELECT — an attempted
    per-quote memo was reverted after `FreeGiftManagementScenarioTest` proved it skips a trim
    when a gift is added mid-request.
- **Adobe Commerce Marketplace EQP readiness** — all 16 severity-10 violations (every one in
  `Test/`) fixed: integration tests run the queue consumer via `Magento\Framework\Shell` instead
  of bare `exec()`, inline test fixture classes extracted to `Test/Integration/Fixture/` (merging
  two identical SMS recorders), unit-test serializer stubs replaced with the real
  `Serializer\Json`, MFTF's MailHog helper fetches via the HTTP client instead of
  `@file_get_contents`. New `composer phpcs-marketplace-check` script + CI step runs the bare
  `Magento2` standard exactly the way Adobe's review does (`--error-severity=10
  --ignore-annotations`, whole repo including `Test/`). `docs/marketplace/` holds the submission
  user guide (Markdown source + reportlab-generated PDF) and plain-text release notes.

- **The `customer_id`/`visitor_id` accessor pair moved into `Model\VisitorIdentityFieldsTrait`** —
  `Notification`, `PendingPopup`, `SurveyPrompt` and `PriceWatch\PriceWatchSubscription` each carried
  the same four methods byte for byte: typed getters/setters over `getData`/`setData` for the
  anonymous-then-stitched-to-customer identity every one of those rows holds. SonarCloud flagged the
  25-line block across all four files. A trait, not a base class, for the same reason
  `RetryRecordFieldsTrait` is one — these otherwise extend Magento's `AbstractModel` directly and share
  no other behaviour. Each class still declares its own `CUSTOMER_ID`/`VISITOR_ID` constants, so
  `self::` resolves per-class and external `Notification::CUSTOMER_ID` references are untouched. Every
  public signature is unchanged, and `phpstan-baseline.neon` needed no edit: PHPStan attributes a
  trait's errors to the using class's file, so the `cast.int`/`cast.string` counts for all four files
  stay exactly as they were (which is also why `RetryRecordFieldsTrait` has no baseline entry of its
  own).

  `Model\PushSubscription` has the same pair but deliberately keeps its own copy: its
  `setCustomerId()` takes a non-nullable `int`, so adopting the trait would widen what that setter
  accepts. Whether that difference is intentional is left alone here.

- **The two SKU autocompletes now share their debounced search-as-you-type half** — `view/adminhtml/
  web/js/segment-sku-autocomplete.js` (the Segment/Campaign "Purchased Product (SKU)" condition) and
  `free-gift-offer-form.js` (each Products row on the Free Gift Offer form) carried the same 25 lines
  of debounce-the-keystroke / ignore-terms-under-2-characters / search / render-if-still-focused logic
  character for character, which SonarCloud flagged as a duplicated block across the two files (10.3%
  duplication on #247's new code, purely because a two-line fix landed inside it). That part moved to a
  new `Ordo_Automation/js/sku-suggest` module, which both now call via `skuSuggest.attach({isField,
  search, render, close})`. The two modules stay otherwise independent, as
  `segment-sku-autocomplete.js`'s own docblock intends: each keeps its own controller endpoint, its own
  field-name predicate, its own dropdown markup, and its own `focusout` handling (they already differed
  there — Free Gift only closes on a SKU field's blur, the segment one on any input's). No behaviour
  change on either page. `Test/js/support/amd-shim.js` grew an `Ordo_Automation/js/...` branch so a
  module under test can pull in another of this module's own files.

### Fixed

- **Every floating promise in the admin JS is now either handled or explicitly ignored** (#247) —
  SonarCloud's quality gate was failing on `new_reliability_rating` (3, against a required 1) from 10
  `javascript:S9383` bugs across `view/adminhtml/web/js`, plus two code smells. The two Fullscreen API
  calls in `campaign-flow-editor.js` genuinely could leave an unhandled rejection in the console when
  the browser refuses the request and now carry a no-op `.catch`, for the same reason the `typeof`
  guards around them already exist. The rest are fire-and-forget by design — `submit()`/`compute()`/
  `refresh()` each end their own chain in `.catch().finally()`, and `searchProducts()` resolves to `[]`
  on any failure — so those call sites are marked with `void`, which changes nothing at runtime. Also:
  `isStaleEmptyPanel()` moved out of `segment-group-modal.js`'s `define()` factory (it closed over
  nothing from it, not even `$`), and the deliberately sequential `await addProductRow(item)` loop in
  `free-gift-offer-form.js` is now documented and marked `NOSONAR` rather than restructured — each
  `addProductRow()` identifies its new row as "one more row than before", so two in flight at once
  would both fill the same one.

- **Nested-group inline panel no longer stays permanently empty after a race on segment form page load** —
  the follow-up to #240's MutationObserver fix: an observer-driven `refreshGroupRows()` scan can catch a
  'group' condition row at the moment its Type select already reads "group" but the row's hidden
  `group_conditions_json` textarea hasn't rendered yet (each field in a dynamicRows record is its own
  asynchronously-rendered UI component), building the inline panel with zero rows from the effective
  `'[]'` — and the already-built guard then skipped that row on every later scan, so the saved group
  conditions never appeared (and, since `sync()` had closed over an empty jQuery set, edits made to the
  empty panel were silently dropped). Caught by `AdminCreateSegmentWithNestedGroupConditionTest` failing in
  CI (run 37191250499: 0 rows found, 2 saved). `refreshGroupRows()` now detects that stale state — a panel
  with zero rows while the now-present textarea holds one or more saved conditions, a combination no
  user-driven path can produce since every edit keeps rows and JSON in step — and tears it down and
  rebuilds. The MFTF test also now waits for the rebuilt rows before counting them, instead of counting the
  instant the panel element shows.

<!-- markdownlint-enable MD024 -->

## [1.1.0] - 2026-09-26

<!-- markdownlint-disable MD024 -->
<!-- This entry bundles several internal iterations into one release, so it legitimately repeats
     "### Added"/"### Fixed" within itself (see .markdownlint-cli2.yaml's own MD024 comment). -->

Verified before tagging: full unit suite green (2780 tests), `phpstan analyse` clean, `cs-check`/
`rector-check` clean, and CI's Integration Tests + API Tests green on `main`.

### Changed

- **Admin config split into six sections instead of one flat "General" list** — `etc/adminhtml/
  system.xml`'s 31 groups (Reorder Reminder through Quiet Hours) were all one long scroll under
  a single `ordo_automation` section. Now grouped under the same "Ordo Automation" tab as six
  left-nav sections: `ordo_automation` (Engagement & Retention, kept as-is), `ordo_b2b` (B2B &
  Sales Operations), `ordo_scoring` (Segmentation & Scoring), `ordo_channels` (Messaging
  Channels), `ordo_tracking` (Tracking & AI Content), `ordo_integrations` (Feeds &
  Integrations). A field's group id and field id are unchanged; only the section prefix of a
  moved group's stored config path changes (e.g. `ordo_automation/sms/enabled` →
  `ordo_channels/sms/enabled`). `Setup\Patch\Data\MigrateSystemConfigSectionSplit` rewrites any
  already-stored `core_config_data` rows for the 22 moved groups on upgrade, so an existing
  install's configured values (API keys, thresholds, delay minutes, etc.) survive the split.

### Added

- **`POST /V1/ordo/ai-agent/quote`** — third and final step of AI-agent commerce readiness (GEO).
  Prices a basket of SKUs+quantities for a shipping destination in one call:
  `Model\AiAgent\AiAgentQuoteManagement` builds a throwaway (never persisted) `Magento\Quote\Model\
  Quote` for exactly the request, runs it through Magento's own price/discount/tax/shipping
  engines via `collectTotals()`, picks the cheapest shipping rate, and reads the totals back into
  one DTO - a price check, not a cart. A SKU that doesn't match any product is skipped and
  reported in `unmatched_skus`, not a request failure. `<resource ref="anonymous"/>` (an AI agent
  has no Magento session) - `Plugin\AiAgent\AuthenticateQuoteRequestPlugin` is the actual gate,
  reading the `Authorization: Bearer <api-key>` header and enforcing
  `Model\AiAgent\ApiKeyAuthenticator`/`InboundRateLimiter` (added in the previous PR) before the
  service method ever runs. See `API.md`'s "AI-agent quote" section for the full request/response
  shape.

- **AI-agent commerce readiness: `ai_agent` product feed + `/.well-known/ai-plugin.json` manifest** —
  first step of AI-agent commerce readiness (GEO). A third `Api\ProductFeed\FeedGeneratorInterface`
  format (`Model\ProductFeed\AiAgentFeedGenerator`), reusing `CatalogFeedProductFetcher` the same way
  the Google Merchant/Meta Catalog feeds do, but emitting a flat JSON array with plain field names
  (`sku`, `name`, `price`, `currency`, `in_stock`, `url`, `image_url`) instead of a platform-specific
  dialect — served at `/ordo/productfeed/aiagent`, refreshed by the existing `Cron\RefreshProductFeed`.
  A discovery manifest at `/.well-known/ai-plugin.json` (`Controller\WellKnown\AiPluginManifest`)
  points an agent at that feed; since this path has no frontName segment for Magento's standard
  router to match, it's served via a new dedicated `App\Router\WellKnownRouter` registered into
  `Magento\Framework\App\RouterList` (`etc/frontend/di.xml`) — the first precedent for a fixed
  top-level route in this module. Both gated behind one new toggle, Stores > Configuration >
  Ordo Automation > AI-Agent Commerce Readiness. Explicitly out of scope for this change: an MCP
  server, headless/programmable checkout, and the `POST /V1/ordo/ai-agent/quote` endpoint (needs its
  own inbound API-key auth + rate limiting design first — this module currently only has outbound
  rate limiting).

- **Inbound API-key auth + rate limiting for AI-agent commerce endpoints** — second step of AI-agent
  commerce readiness (GEO), building the credential/throttling infrastructure a future
  `POST /V1/ordo/ai-agent/quote` endpoint (and any other inbound AI-agent endpoint) will authenticate
  and throttle through. `Model\AiAgent\ApiKeyGenerator`/`ApiKeyAuthenticator` issue and verify opaque
  API keys (only the sha256 hash is ever persisted, in the new `ordo_ai_agent_api_key` table) - no
  admin grid, since these are machine credentials handed to an agent operator out of band; keys are
  managed via three new CLI commands (`ordo:ai-agent:api-key:generate|revoke|list`), the same
  precedent as the existing `ordo:push:vapid:generate`. `Model\AiAgent\InboundRateLimiter` enforces a
  configurable per-API-key requests/minute budget (Stores > Configuration > Ordo Automation >
  AI-Agent Commerce Readiness), a coarse cache-backed abuse guard in the same "acceptable trade-off,
  not worth a DB table" shape as the existing `Model\Approval\ApprovalRateLimiter` - deliberately not
  the DB-claim primitive `Model\RateLimit\ProviderRateLimitStore` uses, since that one paces this
  module's own outbound calls, not inbound traffic it doesn't control the shape of.

- **Referral/advocacy program** (ROADMAP.md candidate) — a customer gets a shareable 8-character referral
  code (`Model\ReferralManager::getOrCreateCode()`, `Controller\Referral\MyCode`); a new customer who
  registers after visiting `ordo/referral/track?ref=CODE` (code stashed on session, redeemed at
  `customer_register_success` by `Observer\RedeemReferralCode`) is recorded as referred
  (`ordo_referral`, `pending`). The referral converts - and a new `referral_converted` campaign trigger
  publishes targeting the REFERRER - the first time the referred customer places an order
  (`Observer\DispatchReferralConvertedCampaigns`, `Model\Referral\FirstOrderChecker`). No new action type:
  a store wires `generate_coupon`/`add_points`/`send_email` onto the trigger via the existing campaign
  builder, same as every other trigger-only feature in this module.

- **Email template version history and restore** (ROADMAP.md candidate) — Magento's own email template
  editor (Marketing > Email Templates) has no version history: saving overwrites the row in place, with no
  way back if an edit breaks a template `send_email` relies on. New `Plugin\Email\SnapshotEmailTemplateVersion`
  snapshots a template's subject/text/styles into `ordo_email_template_version` every time it's saved
  (plugged onto `Magento\Email\Model\ResourceModel\Template::save()` directly, so it fires regardless of
  which admin controller saved it), plus a read-only admin grid with a "Restore" mass action that copies a
  past snapshot back onto the live template - restoring itself creates a fresh snapshot, so it's never a
  dead end. Config-gated (default off): Stores > Configuration > Ordo Automation > Email Template Version
  History.

- **Customer 360 view** (ROADMAP.md candidate) — new admin screen (search by email, same shape as the GDPR
  tool) aggregating everything this module already tracks about one customer onto a single page: lead
  score, loyalty tier, RFM standing (recency/frequency/monetary + score label), NPS, tags, order
  count/lifetime spend, and which currently-enabled segments they qualify for. `Model\Customer360\
  Customer360SnapshotBuilder` reads every value from the same manager/calculator a campaign
  condition/trigger already reads at dispatch time (`CustomerScoreManager`, `LoyaltyTierCalculator`,
  `RfmCalculator`, `CustomerTagManager`, `SurveyPrompt`, `SegmentMatcher`) - no new data, no new tables,
  just one screen instead of five.

- **`review_request_due` campaign trigger** (ROADMAP.md candidate) — new `Cron\ScanReviewRequestDue` finds a
  registered customer's completed order (`sales_order.status = 'complete'`) once
  `ordo_automation/review_request/delay_days` has passed since it was placed, and dispatches the trigger once
  per order (claimed via the new `ordo_review_request_log` table, same crash-safe claim-before-dispatch shape
  as `Cron\SendBrowseAbandonmentReminders`). No new action needed — a store wires whatever it wants
  (`send_email`, `generate_coupon`, `add_points`, ...) onto the trigger via the existing campaign builder.
  Deliberately doesn't cross-check Magento's own `review`/`review_detail` tables for an existing review;
  dispatches unconditionally per completed order, same "one entity, one dedup key" simplicity as every other
  reminder cron in this module — a store that wants to skip already-reviewing customers can add that as a
  campaign condition.

- **Admin grids for Push Subscriptions and Price Watch Subscriptions** (round-2 admin UI/UX audit,
  ROADMAP.md) — `Controller\Track\RegisterPushSubscription`/`RegisterPriceWatch` had no admin-side
  visibility at all; an admin could only infer subscription state indirectly via logs/emails. New
  read-only listings (`ordo/pushsubscription/index`, `ordo/pricewatch/index`) reuse the existing
  `Model\PushSubscription`/`Model\PriceWatch\PriceWatchSubscription` resource models and collections
  (already used by the tracking controllers and scan crons — no new schema), each with its own ACL
  resource and a `MassDelete` so an admin can remove a stale/unwanted subscription directly, plus
  dashboard cards in the "Diagnostics" group alongside Message Log/Cron Run Log.

- **Responsive breakpoints for the GDPR search field, campaign calendar table, and campaign schedule
  calendar** (round-2 admin UI/UX audit, ROADMAP.md) — `dashboard.css`'s `.ordo-input` had a fixed 320px
  `min-width` that overflowed a narrow admin viewport instead of ever shrinking; `campaign_calendar.css`'s
  table had no fallback below tablet width (now scrolls horizontally instead of squeezing);
  `campaign_schedule_calendar.css`'s 7-column month grid didn't shrink its per-day min-height/padding or
  let its nav/legend rows wrap. `flow.css` already had the module's only breakpoint; `segment-form.css`,
  `campaign-form.css`, `whatsapp-template-form.css`, `free-gift-offer-form.css` are noted on ROADMAP.md as
  lower-priority (they already lean on `flex-wrap` throughout).

- **CSV/XML export on the Admin Action Log, Cron Run Log, Order Approval, and Product Feed Run Log grids**
  (round-2 admin UI/UX audit, ROADMAP.md) — these four listings had no `exportButton` at all, unlike every
  other grid's bespoke export controller; added the standard `Magento_Ui` `exportButton` to each
  `ui_component` listing (no new controller code needed, this is a built-in `mui/export/*` component).

### Fixed

- **GDPR "Erase all data" now uses Magento's own confirm modal instead of a native `confirm()`** —
  `view/adminhtml/templates/gdpr/index.phtml`'s erase form relied on `onsubmit="return confirm(...)"`, the
  only screen in the module doing so (every other destructive action, e.g. Segment's `DeleteButton`, uses
  Magento's `mage/backend/confirm` modal via `data-mage-init`). Switched to the same `data-mage-init`
  `confirm` widget pattern, submitting the form by id on confirmation.

- **Real-time lead routing rules (ROADMAP.md candidate)** — automatic, rule-based, round-robin assignment of
  a qualifying lead to a sales rep at the moment they qualify (real storefront registration, or crossing the
  lead-score threshold), distinct from the existing `ordo_sales_rep_email` attribute + weekly
  `Cron\SendSalesRepDigest`, which only ever reported on an already-assigned rep's book. New
  `Model\LeadRoutingRule` entity (`ordo_lead_routing_rule`, mirroring `ScoreRule`'s own flat single-table
  shape: `attribute_code`/`operator`/`value` condition — a blank `attribute_code` is a catch-all match — plus
  a JSON `reps` pool) with full admin CRUD under a new "Lead Routing Rules" dashboard card.
  `Model\LeadRouting\LeadRoutingRuleEvaluator` finds the first enabled matching rule;
  `Model\LeadRouting\LeadAssigner` atomically advances a per-rule round-robin pointer
  (`ordo_lead_routing_rule_state`, same transaction + `SELECT ... FOR UPDATE` shape as
  `CustomerScoreManager::applyDemographicScore()`) and writes the exact same three customer attributes
  `SalesRepEmailContext`/`SendSalesRepDigest` already read — nothing downstream needed to change. New
  `Observer\AssignLeadRoutingRule` wired to both `customer_register_success` and
  `ordo_customer_score_threshold_crossed`; skips a customer who already has any assigned rep (automatic or
  manual) — a one-time assignment, never a silent reassignment. MFTF (`AdminAssignsLeadViaRoutingRuleTest`)
  drives two real storefront registrations through a real admin-created rule and found a real bug: the
  "reps" `dynamicRows` field posts as `$data['reps']['reps']` (component name matching its own dataScope —
  the same nesting `Model\Campaign\CampaignSaveProcessor` already handles for its "triggers"/"actions"
  fields), so `Save.php` originally read the un-nested key and every real submission silently saved an
  empty rep pool. Fixed.

- **"Reorder cycle at risk" segment condition + sales-rep digest signal (ROADMAP.md candidate)** —
  new `Model\ReorderCycle\ReorderCycleDriftCalculator`, computing a "drift ratio" per
  `ordo_reorder_cycle` row (days elapsed since the customer's last order in that SKU, divided by
  their own historically detected average interval — 1.0 means exactly on schedule, above 1.0
  means already running later than their own pattern predicts) and taking the worst ratio across a
  customer's cycles. New `reorder_cycle_at_risk` condition type (`Model\Campaign\Condition\
  ReorderCycleAtRisk`, params `{"ratio_at_least": "0.8"}`), usable in both campaigns and segments
  the same as any other condition — an earlier, standing signal than `Cron\SendReorderReminders`'
  own one-shot "already due" reminder (which effectively fires around ratio 1.0, adjusted by
  `lead_days`). Also surfaced through the existing sales-rep digest: new `Cron\
  TagReorderCycleAtRiskCustomers` (nightly, tags/untags against a configurable threshold,
  `ordo_automation/reorder/at_risk_drift_ratio`, default 0.75) feeds `Cron\SendSalesRepDigest`,
  which now sends a rep a combined digest of both inactive AND at-risk customers (a rep with only
  one signal still gets exactly one email, not a second empty one).

- **Cross-channel fallback for cart abandonment (ROADMAP.md candidate)** — new
  `Cron\SendAbandonedCartFallbackReminders` (off by default,
  `ordo_automation/abandoned_cart/fallback_enabled`). The fixed abandoned-cart reminder email
  (`Cron\SendAbandonedCartReminders`) is now logged to `ordo_message_log` with a real Message-ID,
  the same open-tracking correlation `Model\Campaign\Action\SendEmail` already uses, for any
  registered customer's reminder — the resulting `message_log_id` is stored on the reminder's own
  log row (`ordo_abandoned_cart_reminder_log`, two new columns). Once a configurable delay has
  passed (`fallback_delay_hours`, default 24) with no real "opened" event
  (`ordo_message_log_event`), the fallback cron sends via the real `send_sms`/`send_whatsapp`
  campaign actions directly (a merchant picks one channel, `fallback_channel`) — consent,
  frequency-cap, and quiet-hours gating all apply exactly as a real campaign send would. A guest
  quote's reminder is never logged with a `message_log_id` in the first place (no customer record
  to resolve a phone number from), so fallback only ever applies to registered customers, the same
  limitation the fixed reminder's own campaign dispatch already has.

- **Auto-pick a winner for A/B-split campaign variants (ROADMAP.md candidate)** — new
  `Model\Campaign\SplitWinnerCalculator` and `Cron\AutoPickCampaignSplitWinner` (off by default,
  `ordo_automation/ab_test/auto_winner_enabled`). The manual, weighted `split` campaign action
  already ran variants at their admin-configured weights forever on its own
  (`Model\Campaign\SplitVariantSelector`); this compares each variant's real click-through rate
  (`ordo_message_log`/`ordo_message_log_event`) once every variant has reached a configurable
  minimum sample size (`ordo_automation/ab_test/min_sample_size`, default 100), and permanently
  shifts all future traffic to whichever variant is winning — a one-shot decision recorded in the
  action's own `params` (`winner`/`winner_decided_at`), not a continuous reallocation. Re-editing
  a split's variants in the admin naturally clears the old decision.

- **Test/Integration: `generate_ai_content` real-network fail-soft (`GenerateAiContentActionTest`) and
  `RetryFailedPushSends` cron (`RetryFailedPushSendsTest`)** — close the last two rows in SCENARIOS.md's 2026-09-20
  re-audit, both deliberately `Test/Integration` rather than MFTF since neither needs a browser and neither has a
  live external service to hit in this sandbox/CI (no local Ollama, no real Web Push service). Same
  "override just the one risky external call, everything else real DI" posture as `CampaignSendSmsActionTest`:
  `GenerateAiContentActionTest` points `Model\Ai\OllamaClient` at a real, immediately-refused localhost port so
  `Model\Http\JsonApiClient`'s real cURL call actually throws and is actually caught, not just mocked as returning
  null. `RetryFailedPushSendsTest` substitutes only `Model\Push\PushSender`'s own outbound HTTP call, leaving the
  cron, both resource models, `PushSendRetryQueue`'s backoff math, and a real database entirely real — proving a
  real atomic `claim()`, real exponential backoff, and real dead-lettering after `RetryFailedPushSends::MAX_ATTEMPTS`,
  none of which the existing fully-mocked unit tests could. This closes the module's full test-coverage backlog as
  tracked in `Test/Mftf/SCENARIOS.md` as of this session.

- **MFTF: Meta/Facebook Catalog feed (`AdminMetaCatalogFeedServesRealProductTest`)** — closes SCENARIOS.md §18's
  last open row, mirroring the already-covered Google Merchant feed test (`AdminShoppingFeedRefreshAndServeTest`)
  for the second feed format sharing the same `AbstractFeedAction`/`RefreshNow`/`FeedGeneratorPool` plumbing.
  `MetaCatalogFeedGenerator::renderRow()` silently skips a product missing any required field, including a
  non-empty `default_brand` config value (Meta has no manufacturer-attribute mapping here, only a store-wide
  default) — that config is set before the refresh, or the real product would be silently absent from the feed
  rather than causing a visible test failure.

- **MFTF: scheduled campaign trigger real-fire (`AdminScheduledCampaignTriggerRealFireTest`)** — closes
  SCENARIOS.md §11's last cron gap. `AdminScheduledCampaignCalendarTest` only ever covered the read-only calendar
  preview; nothing confirmed `Cron\DispatchScheduledCampaignTriggers`/`Model\Campaign\ScheduledTriggerScanner`
  actually dispatch a due `scheduled_at` trigger's campaign. Since a scheduled trigger's own dispatch context
  carries no customer/visitor id, `generate_coupon` is used as the one real, non-customer-scoped, externally
  observable action (same "Manage Coupon Codes" grid idiom `AdminCampaignScenarioEndToEndTest` already
  established) — the cron is then forced a second time with no config change to prove `scheduled_at` fires at
  most once ever, not twice.
- **MFTF: Reorder Cycle manual admin actions (`AdminReorderCycleManualActionsTest`)** — closes SCENARIOS.md §8's
  three remaining gaps: "Recalculate Now" (`Controller\Adminhtml\ReorderCycle\RecalculateNow`, a synchronous
  re-run), "Send Reminder Now" (a real email outside the cron's own schedule), and "Build Cart" (populates a real
  quote and redirects into Magento's own Create New Order screen). The latter two are real POSTs against the row's
  own `entity_id` via the same form-submit-with-FORM_KEY technique `AdminDeleteOrdoEntityByFormPostActionGroup`
  already uses for every other `ordo_*` entity's Delete controller; the new `ReorderCycleTestHelper` reads that
  `entity_id` directly (this grid is entirely cron-populated, with no MFTF-reachable UI path to it). Also corrects
  `Test/Mftf/SCENARIOS.md`'s "Suggested next batch" list further — `not_in_segment` (§1b) and
  `AudienceSize`/`RecalculateSegmentAudienceSizes` (§2/§11) turned out to already be covered by existing tests too.
- **MFTF: split action with no usable variants fails closed (`AdminCampaignSplitActionNoUsableVariantsFailsClosedTest`)** —
  closes SCENARIOS.md §28's last open row (previously only unit-tested). A real order-triggered `split` action
  with an empty `variants` list logs and is skipped by `CampaignDispatcher::runSplit()`; an `add_tag` action
  chained right after it in the same flow is the real, database-observable proof the dispatch loop kept going
  past the failed-closed split instead of aborting. Also trims SCENARIOS.md's stale "Suggested next batch" list —
  §27 (web push) and the rest of §28 (split determinism/attribution) turned out to already be fully covered by
  existing tests the list hadn't been updated to reflect.

- **MFTF: campaign multi-touch attribution idempotency (`AdminCampaignAttributionSplitIsIdempotentTest`)** —
  closes SCENARIOS.md §29's last open row. A real `ordo_message_log_event` 'clicked' row is recorded via
  the new `Test\Mftf\Helper\CampaignClickTestHelper` (real clicks only arrive via a signed SendGrid webhook
  this environment can't produce, same reasoning `MessageLogTestHelper` already documents for
  `ordo_message_log` itself), tied to the exact log row a real order-triggered `send_email` just wrote.
  `Cron\ComputeCampaignAttribution` is then forced to run twice via `CronScheduleHelper`, and the Campaign
  grid's "Attributed revenue" cell is asserted byte-identical both times — proving its delete-then-reinsert
  recomputation never doubles the credited amount.

- **Nightly OWASP ZAP full (active) scan (`.github/workflows/zap.yml`)** — free DAST scan against
  a live Magento install built with the same steps `api-tests.yml` already uses, runs on a nightly
  cron (offset from `mftf.yml`'s) plus `workflow_dispatch` — not on every push, both because of
  the full Magento install and because an active scan runs longer than a passive baseline would.
  The install is built fresh each run and discarded after, so active attack payloads never touch
  a shared/persistent environment. Report is a CI artifact, not an auto-filed issue, and does not
  fail the build yet — a first pass to gauge signal-to-noise before turning on `fail_action`.

### Fixed

- **`cart_abandoned` campaign no longer fully suppressed by an email consent withdrawal** —
  `Cron\SendAbandonedCartReminders`'s email-consent check previously skipped the *entire* row,
  including `dispatchCampaigns()`, whenever a registered customer had withdrawn email consent.
  That blocked non-email campaign actions (`add_tag`, `generate_coupon`, ...) too, even though they
  have nothing to do with email — every channel action (`send_email`/`send_sms`/`send_push`/
  `send_whatsapp`) already checks `ConsentManager` itself before sending, the same way
  `Cron\SendBrowseAbandonmentReminders`'s dispatch-only design already relied on. The consent
  check now only gates the fixed reminder email this cron sends directly (bypassing the campaign
  engine's own per-action gate); the `cart_abandoned` trigger itself always dispatches.

### Added

- **Guest-facing price-drop/back-in-stock notifications** — closes the real gap both scan crons'
  own docblocks flagged: a guest (no `customer_id`) watching a product could never actually be
  notified, since every condition/action a `price_drop`/`back_in_stock` campaign can run assumes a
  real customer. `Controller\Track\RegisterPriceWatch` now accepts an optional `email` param for an
  anonymous registration (validated, never required — an anonymous watch with no email still
  registers exactly as before, it just never gets notified); `PriceWatchSubscriptionManager`
  captures it into a new `guest_email` column, refreshing it on re-registration without ever
  erasing an address already on file. `Cron\AbstractPriceWatchScanCron` now sends a guest with a
  captured email a direct notification via the new `Model\PriceWatch\GuestPriceWatchNotifier`
  (reusing `Model\Cron\ReminderEmailSender`, the same extraction five other reminder crons already
  share, rather than a sixth copy of that shape) instead of silently doing nothing — same
  claim-before-send/rollback-on-failure safety as the customer path. `window.ordoSubscribeToPriceWatch()`
  in `tracker.js` grew a matching optional third `email` argument.

- **Local LLM (Ollama) content generation (ROADMAP.md "Candidate new features")** — a new
  `generate_ai_content` campaign action calls a self-hosted Ollama instance
  (`Model\Ai\OllamaClient`, mirroring `Model\Http\JsonApiClient`'s shape) to personalize content
  per customer from context already in the dispatch, e.g. `{{customer_first_name}}` placeholders
  in the configured prompt — no data leaves the store, consistent with this module's "no
  external MA subscription" positioning. Same always-write-something-into-context convention as
  `AddDynamicContent`/`AddProductRecommendations` (`output_key`, defaults to
  `ai_content_html`), and the same fail-soft posture as every other send action: disabled, no
  prompt configured, or a timeout/unreachable Ollama instance all fall back to the action's own
  configured static text rather than blocking or failing the dispatch. Outbound calls go through
  the existing `OutboundRateLimiter` so a queue burst can't flood a local instance. New "AI
  Content (self-hosted Ollama)" admin config group (Stores > Configuration > Ordo Automation),
  with dedicated `prompt`/`output_key`/`fallback` fields on the Flow canvas (not the generic
  "Params (JSON)" fallback textarea) and a "Test Connection" button on the config page itself
  (`Controller\Adminhtml\Ai\TestConnection`) that calls the real `OllamaClient::generate()` path
  with a trivial prompt, so a misconfiguration is caught immediately instead of only being
  discovered via the action's own silent fail-soft fallback during a real campaign dispatch.
  Verified end to end against a real, locally-running Ollama instance (a real click through the
  admin Flow canvas, a real save, a real `CampaignDispatcher::dispatch()` call) - caught and
  fixed two real bugs that unit tests alone had missed: the "Test Connection" button's AJAX call
  was missing the `form_key` Magento's admin CSRF check silently requires (redirected to the
  Dashboard with no exception logged, breaking `response.json()`), and `prompt`/`fallback` were
  missing from `CampaignSaveProcessor::DEDICATED_PARAM_FIELDS` (only `output_key` was already
  present, inherited from `add_dynamic_content`), so every `generate_ai_content` action saved
  through the admin UI silently dropped its prompt and fallback text.

<!-- markdownlint-enable MD024 -->

## [1.0.0]

<!-- markdownlint-disable MD024 -->
<!-- This single entry bundles a long run of pre-1.0 internal iterations into one release, so it
     legitimately repeats "### Added"/"### Changed"/"### Fixed" many times within itself, unlike
     every later version's own one-shot section (see .markdownlint-cli2.yaml's own MD024 comment). -->

First git-tagged release — every version before this one was a documentation-only checkpoint in
this file, never a real `git tag`. Verified before tagging: the full MFTF matrix green on `main`
(7/7 groups), and `Test/Api`'s real REST-functional suite green against a fresh install (new CI
pipeline, `.github/workflows/api-tests.yml`).

### Added

- **API reference documentation** — a new wiki page (`docs/wiki/API-Reference.md`) documenting
  every public HTTP endpoint suitable for a custom/headless frontend: the full REST API
  (`/rest/V1/ordo/...`) endpoint map with its auth model (admin ACL vs `self` vs `anonymous`),
  the unauthenticated on-site tracking endpoints (`/ordo/track/...`) `tracker.js` itself uses,
  the inbound webhook's HMAC signing scheme, and a runnable `curl` example under every endpoint.
- **`Test/Api` wired into CI** (`.github/workflows/api-tests.yml`) — this module's own
  cURL-based REST-functional test suite existed but was never run by any pipeline; this gives it
  a real, fresh Magento install every run (no Selenium, so meaningfully cheaper than the MFTF
  pipeline).
- **Public repositioning**: "Ordo — Marketing Automation for Magento Open Source" as the
  consistent tagline across README (EN/PL), the wiki, and the hero image — the brand name itself
  stays "Ordo" rather than folding "Magento" into it (Adobe's own Marketplace naming guidance
  discourages that pattern).

- **Price-drop & back-in-stock alerts (ROADMAP.md "Candidate new features")** — a customer or
  visitor can opt in on a product's page to be notified when its price drops or it comes back in
  stock, without needing to check back manually:
  - New `ordo_price_watch_subscription` table, keyed by nullable `customer_id`/`visitor_id`
    (same anonymous-then-stitched identity shape as `ordo_push_subscription`) plus `product_id`
    and `watch_type` (`price_drop`|`back_in_stock`), tracking the last known price/stock so a
    scan only fires on an actual change, not every tick.
  - `Model\PriceWatch\PriceWatchSubscriptionManager` registers a watch idempotently (by identity +
    product + watch type) via `Controller\Track\RegisterPriceWatch` — same CSRF/identity trust
    model as `Controller\Track\RegisterPushSubscription`, factored into a shared
    `Model\Track\VisitorIdentityResolver` both controllers now use.
  - `Cron\ScanPriceDropAlerts`/`Cron\ScanBackInStockAlerts` (new `Cron\AbstractPriceWatchScanCron`
    base class for the shared claim/dispatch mechanics) detect a real price decrease or a
    false→true stock transition for a known customer and dispatch two new campaign triggers,
    `price_drop`/`back_in_stock` (`Api\Data\CampaignTriggerInterface`). A guest (visitor-only)
    watch still gets its baseline refreshed but never dispatches a campaign, since campaign
    conditions in this module assume a `customer_id`.
  - New "Price-Drop & Back-In-Stock Alerts" admin config group (Stores > Configuration > Ordo
    Automation).

- **Predictive send-time optimization (ROADMAP.md "Candidate new features")** — `send_email`
  campaign actions can now opt in (`"use_optimal_send_time": true` in that action's own `params`
  JSON, default off — no behavior change for existing campaigns) to defer to each customer's own
  historically-best email open/click hour instead of sending immediately.
  - `Model\Campaign\SendTimeOptimizer` — histogram over `ordo_message_log_event`/`ordo_message_log`
    (`channel = 'email'` only — the only channel with open/click timestamps), bucketed into the
    customer's local hour via the existing `CustomerTimezoneResolver`; returns `null` (don't
    optimize) below a minimum sample size.
  - `Model\Campaign\SendTimeOptimizationGate` — same "defer via
    `CampaignDispatcher::deferActionUntil()`" shape as `QuietHoursGate`, checked before it in
    `Action\SendEmail` so a resumed attempt still re-checks quiet hours.

- **Persisted per-subscription retry for send_push (ROADMAP.md "Communication channels")** —
  closes the last remaining gap in `SendRetrier`-exhausted sends: `send_email`/`send_sms`/
  `send_whatsapp` already got a persisted retry queue, `send_push` was deliberately excluded
  because it fans out to every one of a customer's registered subscriptions per `execute()` call,
  so a whole-action retry (like `Model\Campaign\MessageSendRetryQueue`) would risk re-sending to
  subscriptions that already succeeded the first time.
  - New `ordo_push_send_retry` table + `Model\Push\PushSendRetryQueue` retry a single
    subscription's send (not a whole action), same exponential-backoff/atomic-claim shape as
    `ordo_message_send_retry`.
  - `Model\Push\PushSubscriptionSender` is a new collaborator extracted from `SendPush`'s
    per-subscription loop body, shared by `SendPush` and the new `Cron\RetryFailedPushSends` so
    the two can't drift on what counts as a permanently-dead subscription vs. a transient failure
    worth another try.
  - `Cron\RetryFailedPushSends` re-attempts due rows every 10 minutes, going straight through
    `PushSubscriptionSender` rather than `Model\Campaign\ActionPool` since this isn't a whole
    campaign action — if the subscription itself no longer exists (unsubscribed, or already
    deleted by a prior `SubscriptionGoneException`) the retry row is simply dropped.

- **Customer Lifetime Value (CLV) scoring (ROADMAP.md "Candidate new features")** — a
  forward-looking counterpart to the existing RFM (`Model\Rfm\RfmCalculator`):
  - `Model\Clv\ClvCalculator` projects each customer's future value with the standard, explainable
    CLV formula (average order value x annualized purchase frequency x a projection window),
    derived from `sales_order` the same way `RfmCalculator` derives its own inputs, cached/stored
    the same way (a time-bounded in-memory cache in front of a precomputed table).
  - `Cron\RecomputeClvScores` refreshes the new `ordo_customer_clv_score` table nightly, mirroring
    `Cron\RecomputeRfmScores`.
  - New `clv_at_least` campaign/segment condition (`Model\Campaign\Condition\ClvAtLeast`) matches
    on projected CLV, the forward-looking counterpart to `monetary_total_at_least`.
  - New "Average projected CLV" dashboard KPI tile.
  - New "Customer Lifetime Value (CLV)" admin config group (Stores > Configuration > Ordo
    Automation) for the projection window (years) and minimum tenure floor (months).
- **Two-way SMS/WhatsApp conversation handling (ROADMAP.md "Candidate new features")** —
  captures inbound replies instead of only the delivery-status callbacks handled until now, with
  a MANDATORY, non-configurable STOP-keyword opt-out — this is the compliance-critical piece of
  this change and cannot be disabled by config:
  - New `ordo_conversation_message` table records every inbound SMS/WhatsApp reply, best-effort
    matched to a `customer_id` by looking up the phone number against a prior `ordo_message_log`
    send (same "identity may not be known yet" shape used elsewhere in this module).
  - `Model\Conversation\InboundMessageProcessor` is the single funnel both providers' inbound
    replies pass through, so the STOP-keyword handling can't drift between Twilio and Meta.
    `Model\Conversation\StopKeywordDetector` matches STOP/UNSUBSCRIBE/CANCEL/END/QUIT
    case-insensitively against the whole trimmed message body; a match immediately revokes
    consent through the exact same `Model\ConsentManager` every other channel already checks
    before sending (not a new parallel opt-out mechanism), and both the revocation and the
    (rare) case where the customer couldn't be resolved are logged for audit.
  - New `Controller\Sms\Reply` (`/ordo/sms/reply`) is a separate, X-Twilio-Signature-verified
    webhook URL for inbound SMS — Twilio requires its own webhook config ("A Message Comes In")
    distinct from the per-send `statusCallback` URL `Controller\Sms\StatusCallback` already
    handles.
  - `Controller\WhatsApp\Webhook` now also parses the `messages` array Meta's Cloud API sends
    inbound replies in, alongside the `statuses`/`message_template_status_update` arrays it
    already handled — Meta carries both in the same payload/URL, so no new controller was
    needed there.
  - New read-only "Conversations" admin grid (`Controller\Adminhtml\ConversationMessage\Index`,
    linked from the module Dashboard) is the conversation view tied to the customer record,
    filterable by Customer — the smallest coherent way to ship this given the module has no
    existing extension point on the core customer edit page to hang a tab off of.
  - Deferred for a later pass: a customer-edit-page tab/block (no existing extension point to
    build on yet — the plain grid above covers the same need for now), and non-text WhatsApp
    reply types (media/location/interactive) — every inbound message is still captured and
    STOP-checked regardless of type, only the stored body defaults to empty for anything but
    plain text.
- **Multi-touch attribution / revenue-per-campaign reporting (ROADMAP.md "Candidate new
  features")** — a new reporting layer, additive to the existing single-touch
  `ordo_campaign_outcome_log` (`Model\CampaignOutcomeLogger`'s first-plausible-match conversion
  tracking, which is unchanged and still used for whatever depends on it today):
  - New `ordo_campaign_attribution` table (one row per order_id+campaign_id) holds an equal-weight
    linear attribution split of an order's revenue across every distinct campaign the customer
    clicked through (`ordo_message_log_event` `TYPE_CLICKED`, joined via `ordo_message_log` for
    `campaign_id`) within a configurable lookback window — see `Model\Campaign\AttributionCalculator`'s
    docblock for why linear (equal-weight) was chosen over first-touch/last-touch/time-decay.
  - `Cron\ComputeCampaignAttribution` recomputes it idempotently every hour for orders placed
    within the window, the same "cron recomputes an aggregate table" shape as
    `Cron\RecomputeRfmScores`.
  - New "Multi-Touch Campaign Attribution" admin config group (Stores > Configuration > Ordo
    Automation) for the attribution window in days (default 14, via `Helper\Config::getAttributionWindowDays()`).
  - New "Attributed Revenue" column on the Campaign grid (`Ui\Component\Listing\Column\
    CampaignAttributedRevenue`), reading `AttributionCalculator::getAttributedRevenueForCampaigns()`
    in one bulk query per grid page rather than one query per row.
  - Deferred: a dashboard KPI tile (shipped as a Campaign grid column only for this pass) and a
    real-time/inline observer on order placement (a cron pass over recent orders was chosen
    instead, since attribution for an order depends on the customer's whole recent
    click-through history rather than anything available at the moment the order is placed).
- **Generic outbound webhook action + inbound webhook trigger (ROADMAP.md "Candidate new
  features")** — a two-way, signed integration point for external systems (ERP/CRM/PIM), beyond
  today's provider-status-only inbound webhooks:
  - `Model\Campaign\Action\SendWebhook` (`send_webhook` action) POSTs a JSON payload built from
    the campaign/trigger context to an admin-configured URL, signed with HMAC-SHA256 over the raw
    body via `Model\Webhook\WebhookSignatureValidator` and sent as the `X-Ordo-Signature` header
    (`sha256=<hex digest>`, the same shape Meta's `X-Hub-Signature-256` uses). Reuses
    `Model\Http\JsonApiClient`, `Model\RateLimit\OutboundRateLimiter`, `SendRetrier`, and
    `MessageSendRetryQueue` — the same HTTP/retry/rate-limit plumbing every other outbound action
    already uses.
  - `Controller\Webhook\Receive` (`/ordo/webhook/receive`) verifies the same `X-Ordo-Signature`
    header against a store-configured secret before trusting the payload (401 on mismatch, same
    signature-first pattern as `Controller\WhatsApp\Webhook`/`Controller\Sms\StatusCallback`),
    then dispatches the new `webhook_received` campaign trigger
    (`CampaignTriggerInterface::TRIGGER_WEBHOOK_RECEIVED`) with the payload as context.
  - New "Webhooks" admin config group (Stores > Configuration > Ordo Automation) for the outbound
    URL, outbound signing secret, inbound signing secret, and a Max Requests Per Second throttle.
  - Deferred for a later pass: multiple simultaneous webhook endpoints/secrets per store (this cut
    ships one outbound URL/secret pair and one inbound secret per store scope), and routing the
    inbound dispatch through the existing async queue (`Model\Queue\CampaignDispatchConsumer`)
    rather than calling `CampaignDispatcher::dispatch()` synchronously inline — the same
    direct-call shape `Cron\SendAbandonedCartReminders` already uses.
- **Second product feed format: Meta Catalog (CSV).** Alongside the existing Google Merchant
  Center RSS+g: feed, a store can now publish a Meta (Facebook/Instagram) Commerce Manager CSV
  feed at `/ordo/productfeed/metacatalog`, refreshed on the same schedule and with the same
  multi-store/health-history support already shipped for the Google feed. Introduced
  `Api\ProductFeed\FeedGeneratorInterface` (implemented by both `GoogleMerchantFeedGenerator` and
  the new `MetaCatalogFeedGenerator`) and `Model\ProductFeed\FeedGeneratorPool` — the same
  interface-plus-pool shape `Api\AdAudience\SyncClientInterface`/`SyncClientPool` already use —
  so `Cron\RefreshProductFeed` and `Controller\Adminhtml\ProductFeed\RefreshNow` generate and
  cache every registered format without knowing which formats exist. New config group "Meta
  Catalog Feed" (`ordo_automation/meta_catalog_feed/{enabled,default_brand}`) — a default brand
  is required per Meta's feed spec, and this module has no per-product brand attribute mapping,
  so a product is skipped from the feed entirely when none is configured. `MetaCatalogFeedGenerator`
  converts the base price to the store's display currency (`Store::getBaseCurrency()->convert()`)
  before writing it, rather than tagging the unconverted base price with the display currency
  code — the correct behavior from the start, unlike the pre-existing bug in the Google feed
  (tracked separately in ROADMAP.md's "Multi-currency correctness" section).

### Fixed

- **`etc/db_schema_whitelist.json` was missing from the repo entirely**, despite `etc/db_schema.xml`
  defining dozens of tables — declarative schema has no way to persist a table/column without a
  matching whitelist entry, so on a fresh install `setup:upgrade` silently created none of this
  module's tables. Generated against a real Magento 2.4.9 instance
  (`bin/magento setup:db-declaration:generate-whitelist`) and verified live: a clean `setup:upgrade`
  now creates all of this module's tables, confirmed by counting rows in
  `information_schema.tables`.

- **GDPR export/erasure (`Model\Gdpr\CustomerDataTableProvider`) was missing 8 of the 24 tables
  that carry a `customer_id` column.** The class's own docblock already documented going stale
  once before; a full re-check against `etc/db_schema.xml` found it had gone stale again —
  `ordo_browse_abandoned_reminder_log`, `ordo_campaign_attribution`,
  `ordo_campaign_scheduled_action`, `ordo_conversation_message`, `ordo_customer_clv_score`,
  `ordo_price_watch_subscription`, `ordo_push_send_retry`, and, most seriously,
  `ordo_visitor_event` — this class used to correctly document that table as visitor-id-only, but
  `Observer\StitchVisitorIdentity` had since added a nullable `customer_id` column to it, silently
  making that reasoning wrong. A customer's browsing history, once linked to their account, was
  neither erased nor exported by a GDPR data-subject request. Added all 8 tables; the class's
  docblock no longer asserts the list is permanently complete without saying to re-verify it.

- **No concurrency control across processes for outbound provider calls (ROADMAP.md
  "Communication channels").** `Model\RateLimit\OutboundRateLimiter` (spaces consecutive
  Twilio/WhatsApp/Push/webhook calls apart) was `CacheInterface`-backed — a read-then-write race,
  its own old docblock admitted: "a handful of truly concurrent callers could each read the same
  pre-update last-call time and under-throttle briefly." Multiple queue consumer instances and
  overlapping cron runs genuinely can call the same provider at the same moment from different
  processes, each with its own racy pacing state. Replaced with `Model\RateLimit\
  ProviderRateLimitStore`, a new `ordo_provider_rate_limit` table claimed via a single atomic
  `INSERT..ON DUPLICATE KEY UPDATE` — the same atomic-conditional-UPDATE idiom this module already
  uses for cross-process coordination elsewhere (`ResourceModel\MessageSendRetry::claim()` and
  friends), just applied to pacing instead of a one-shot claim. `OutboundRateLimiter`'s public API
  (`throttle(string $channel, float $maxPerSecond)`) is unchanged, so its 4 existing callers
  (`TwilioSmsSender`, `WhatsAppSender`, `PushSender`, `SendWebhook`) needed no changes.

- **Every real page load of the campaign builder (Flow canvas, `ordo/campaign/edit`) threw a
  circular-dependency error.** `Model\Campaign\ActionPool`'s array argument constructs every
  registered action eagerly (`etc/di.xml`) — one of those, any `Send*` action, takes
  `Model\Campaign\QuietHoursGate`, which itself took `CampaignDispatcher` directly, and
  `CampaignDispatcher` takes `ActionPool`: a genuine constructor cycle in the concrete class graph
  (`ActionPool -> Send* -> QuietHoursGate -> CampaignDispatcher -> ActionPool`). Mock-based unit
  tests never caught this, since a mock never actually walks the real object graph — it only
  surfaced the moment something constructed `ActionPool` for real, i.e. every single admin
  request to the campaign editor. Fixed by wiring `QuietHoursGate`'s `campaignDispatcher` argument
  to `CampaignDispatcher\Proxy` in `etc/di.xml`, the same break-the-cycle-with-a-Proxy pattern
  already used for `SegmentMatcher`/`ConditionGroupEvaluator` right above it. Added
  `Test/Integration/ActionPoolDependencyGraphTest.php` (real `ObjectManager`, no mocks) as a
  regression guard, since this exact class of bug is invisible to every other test in this suite.
- **`setup:upgrade` failed on a fresh/incremental install with a MySQL syntax error** on any table
  whose `db_schema.xml` comment contained an apostrophe — the declarative schema installer emits
  that comment inside a single-quoted `COMMENT='...'` clause without escaping it. Eleven table
  comments across this module had one (mostly plain possessives — "customer's", "campaign's",
  etc.), most dating back well before this session; this had evidently never been exercised by
  CI (which only ever does a single fresh install per run, and apparently none of the affected
  ALTER paths triggered there) but reliably broke `setup:upgrade` against any database that
  already had these tables from an earlier install. Reworded all eleven to drop the apostrophe
  without changing meaning, and documented "no apostrophe in `db_schema.xml` table comments" as
  a hard rule in `AGENTS.md` so it stops being tribal knowledge someone has to rediscover the
  hard way.

- **Three multi-currency correctness bugs (ROADMAP.md "Multi-currency correctness" audit),
  all financially relevant on any store with more than one allowed currency:**
  - `Model\FreeGiftManagement` compared the admin-configured, implicitly-base-currency
    `min_subtotal` tier threshold against `Quote::getSubtotal()` (display currency) instead of
    `Quote::getBaseSubtotal()` (base currency) — on a store allowing multiple currencies,
    exchange-rate movement could push a cart across the threshold in the wrong direction,
    granting or denying a free gift incorrectly. Now compares against the base-currency subtotal.
  - `Model\CreditLimitCalculator::getUsedCredit()`/`getUsedCreditForCustomers()` summed
    `sales_order.total_due` (order currency), mixing currencies if a customer had orders placed
    under more than one currency — a real risk of `Plugin\Quote\BlockOverLimitCheckout` wrongly
    blocking/allowing checkout and `Cron\SendCreditLimitAlerts` firing on a wrong number. Both
    now sum `base_total_due` instead.
  - `Model\ProductFeed\GoogleMerchantFeedGenerator` read `getFinalPrice()` (base currency, from
    `catalog_product_index_price`) but tagged it with the store's display currency code with no
    conversion — on a store where display currency != base currency, every price in the feed was
    off by the currency rate, which Google Merchant Center flags as a landing-page price
    mismatch. Now converts through `Store::getBaseCurrency()->convert()` before emitting.

- **The order-approval REST API's decision endpoints had no rate limiting.**
  `/V1/ordo/order-approvals/:token/{approve,reject}` are anonymous, token-only endpoints — the
  same trust model the email-link controllers (`Controller\Approval\{Approve,Reject}`) use, which
  already had a 10-attempts/15-minute limiter. That limiter used to be enforced only by the
  controllers' own pre-check, so the REST API path (called directly by `webapi.xml`, no
  controller involved) was reachable with zero throttling. Moved the check into
  `Model\OrderApprovalManagement` — the one place both channels already share — so both get the
  same protection from one call site instead of each channel needing its own. A rate-limited REST
  call now gets a proper `HTTP 429`.

- **GDPR erasure/export silently missed seven customer-keyed tables.**
  `Model\Gdpr\CustomerDataTableProvider` — introduced to be the single source of truth for both
  the eraser and the exporter — was itself missing `ordo_customer_rfm_score`,
  `ordo_trigger_outcome_log`, `ordo_campaign_outcome_log`, `ordo_push_subscription`,
  `ordo_reorder_cycle`, `ordo_offer`, and `ordo_credit_limit_alert_log`, all of which carry a
  real `customer_id` column. A customer's erasure/export request neither deleted nor exported
  RFM scores, trigger/campaign outcome history, push subscriptions, reorder cycle predictions,
  B2B offers, or credit-limit alert history. Added all seven to the shared list.
- **SMS/WhatsApp delivery-status webhooks could regress an already-final message status on a
  redelivered event.** `Controller\Email\StatusCallback` already guarded against this (a
  redelivered SendGrid `delivered` event can't downgrade a message already marked
  bounced/failed/opted-out), but `Controller\Sms\StatusCallback` (Twilio) and
  `Controller\WhatsApp\Webhook` (Meta) applied every incoming status unconditionally — both
  providers redeliver webhooks at-least-once, so both channels were exposed to the same bug.
  Extracted the shared rank table into `Model\MessageLog\StatusDowngradeGuard` and wired it into
  all three controllers.

### Added

- **Scheduled Campaign Calendar** (`ordo/campaign/schedulecalendar`), closing ROADMAP.md's
  "Scheduled (date-based) campaigns: calendar view" item — a real month-grid calendar plotting
  which day each enabled campaign's `scheduled_at`/`recurring_schedule` trigger fires (or fired),
  reusing `Model\Campaign\ScheduledTriggerScanner`'s own cron-expression matching (new public
  `matchesCronExpressionDate()`) to expand a recurring schedule across the visible month instead
  of re-implementing recurrence rules. Kept as its own screen rather than a view-toggle on
  "Campaign Action Timeline" (`ordo/campaign/calendar`): that page has no view-switching
  mechanism and was deliberately renamed away from calendar/date framing since most campaigns
  fire on customer events, not fixed dates — only scheduled/recurring ones have real fire dates,
  so the new calendar only makes sense scoped to that subset. Each day cell links straight
  through to its campaign's edit page; cross-linked from both the Dashboard and the Timeline
  page.
- **Browse-abandonment campaigns**, a new `browse_abandoned` trigger one step earlier in the funnel
  than the existing `cart_abandoned` reminder. `Cron\SendBrowseAbandonmentReminders` scans the
  short-lived `ordo_visitor_event` table (already populated by `VisitorEventLogger`/`Controller\
  Track\Event` for `product_view` events) for registered customers (`customer_id` set) who viewed
  a product at least `delay_minutes` ago (new `Helper\Config::getBrowseAbandonmentDelayMinutes()`,
  default 60) and placed no order since that view, then dispatches `browse_abandoned` for each —
  capped per customer/product via a new `ordo_browse_abandoned_reminder_log` table, claimed
  before dispatch and rolled back on failure the same way `SendAbandonedCartReminders` claims its
  own log row before sending. Unlike `cart_abandoned`, this cron has no built-in reminder email of
  its own — there's no cart/order entity to summarize into a fixed template, so a store wires
  whatever action it wants onto the trigger via the campaign builder. New `Ordo\Automation\Api\
  Data\CampaignTriggerInterface::TRIGGER_BROWSE_ABANDONED` constant and a
  `Model\Config\Source\TriggerEvent` option make it selectable in the campaign trigger dropdown;
  new "Browse Abandonment" group in `Stores > Configuration > Ordo Automation` exposes
  enabled/delay_minutes/max_reminders. Scoped to `product_view` only, not `category_view` — see
  the cron's own docblock for why.

- **Mass actions on the last three grids without one: MessageLog, ReorderCycle, and Rfm**,
  closing the admin-platform ROADMAP.md gap noting these were the only grids left with
  checkboxes that did nothing. MessageLog and ReorderCycle get plain mass-delete
  (`Controller\Adminhtml\MessageLog\MassDelete`, `Controller\Adminhtml\ReorderCycle\MassDelete`) —
  both are computed/logged rows with nothing else to bulk-toggle, same reasoning
  `Controller\Adminhtml\WhatsAppTemplate\MassDelete` already used for its own mass-delete-only
  scope. Rfm is different: its grid has no stored entity of its own to delete at all — it's
  `customer_entity` live-joined to a `sales_order` aggregate (see
  `Model\ResourceModel\Rfm\Grid\Collection`'s docblock) — so deleting the listed rows would mean
  deleting customers. What it does have that's actually deletable is
  `ordo_customer_rfm_score`, the precomputed percentile/quintile cache
  `Cron\RecomputeRfmScores` maintains for the same customer ids; its mass action
  (`Controller\Adminhtml\Rfm\MassDelete`, backed by a new
  `Model\Rfm\RfmCalculator::resetScoresForCustomers()`) clears the selected customers' cached
  rows instead — the grid's real equivalent of "mass-delete", since `getPercentileRanks()`
  already falls back to computing a customer live and the next scheduled recompute repopulates
  the row regardless.
- **Flow canvas: undo/redo, node duplication, and an inline "Send test" button**, closing the
  rest of the campaign-engine ROADMAP.md "Flow canvas UX" gap (palette search/filter already
  closed it partway). Undo/redo (toolbar buttons or Ctrl/Cmd+Z, Ctrl/Cmd+Shift+Z or +Y) keeps an
  in-memory stack of full canvas snapshots for the page's lifetime — structural edits (add/
  remove/move a node, connect/disconnect two) push a history entry immediately, field edits are
  debounced so typing doesn't burn one entry per keystroke; nothing here is persisted, it only
  covers in-page edits until "Apply flow to form & Save" or a reload. A new "⧉" button next to
  each node's delete button duplicates it — same kind/type plus every one of its own current
  field values (not just what was last saved), landing slightly offset with no connections
  copied. `send_email`/`send_sms`/`send_whatsapp` action nodes also get a "Send test" button that
  posts to the same `Controller\Adminhtml\TemplateTestSend\Send` endpoint the standalone Template
  Test Send page already uses, so a merchant can test-send a node's exact current template/
  message/params before ever clicking Apply — `send_push`/condition/trigger nodes don't get the
  button (no equivalent test-send exists for push, same reasoning as that controller's own
  docblock).
- **One-click "Build Cart" action on the Reorder Cycles grid**, closing the other half of the
  commerce-features ROADMAP.md gap "Send Reminder Now" only partly closed — an admin can now
  actually start an order for a detected reorder cycle, not just nudge the customer by email.
  New `Model\ReorderCycle\ReorderCartBuilder` reuses Magento's own admin order-creation machinery
  (`Backend\Model\Session\Quote` + `Sales\Model\AdminOrder\Create`) — the exact same session-backed
  quote a merchant building an order by hand already goes through — rather than inventing a
  parallel cart-building path: sets the customer and their own store on that shared admin session,
  adds the reorder cycle's product, then redirects straight into the real "Create New Order"
  screen with the cart already populated.
- **Client-side rate limiting for outbound Twilio/Meta Graph API/Web Push calls.** Every send used
  to be one unbatched HTTP call with zero regard for the provider's own documented rate limit —
  a campaign or cron (`Cron\SendWinBackEmails` and friends already loop over a whole audience
  serially) reaching thousands of customers in one tick could hammer Twilio/Graph API/a push
  service well past what it allows. New `Model\RateLimit\OutboundRateLimiter` spaces consecutive
  calls to the same channel at least `1/max_requests_per_second` seconds apart (a short `usleep()`
  pace-setter, not a hard reject — `SendRetrier` still handles an actual `429` if the provider's
  own limit is hit anyway), wired into `TwilioSmsSender`/`WhatsAppSender`/`PushSender`'s real HTTP
  call sites. Configurable per channel (`Twilio`/`WhatsApp`/`Push` sections in system.xml),
  `0` disables throttling entirely; conservative non-zero defaults (Twilio 1/s, WhatsApp 5/s, Push
  20/s) so this protects an upgraded install without any config change required.
- **Import for campaigns and segments**, the other half of the export capability that already
  existed (`Controller\Adminhtml\{Campaign,Segment}\Export`) — a merchant can now bring a
  previously-exported JSON definition back in, not just take one out. New "Import
  {Campaign,Segment}" buttons on each grid open a small upload page
  (`Controller\Adminhtml\{Campaign,Segment}\ImportForm`); the POST handler
  (`Controller\Adminhtml\{Campaign,Segment}\Import`) hands the decoded file to a new
  `Model\Campaign\CampaignImporter`/`Model\Segment\SegmentImporter`. Deliberately its own class
  rather than reusing `CampaignSaveProcessor`/`SegmentSaveProcessor`: those expect the admin
  form's own posted shape (`params_json`/dedicated-fields-to-merge), not Export's already-clean
  `{type, params, sort_order}` shape — forcing one through the other would mean re-encoding
  params back into a fake `params_json` string just to have it immediately decoded again. Always
  creates a brand-new entity, never overwrites an existing one, exactly like Export's own "no
  entity ids in the payload" promise; a malformed/unknown-type row is dropped rather than failing
  the whole import (same fail-soft philosophy the save processors already apply to a
  hand-crafted/tampered form POST), while a fundamentally wrong file (missing name, wrong
  `export_type`) is rejected outright with a clear error message.
- **Dashboard drill-down KPIs for stuck order approvals and failed cron runs**, closing the
  admin-platform ROADMAP.md gap where neither was visible without navigating to their grids first.
  Two new clickable cards on `ordo/dashboard/index`: "Order approvals stuck" (pending approvals
  already past `Cron\EscalateStalePendingApprovals`'s own escalation cutoff — the exact same
  `OrderApproval\Collection::addStalePendingFilter()` query that cron uses, so the count always
  agrees with which rows it would act on) and "Crons failed (last 24h)" (`ordo_cron_run_log` rows
  at `LEVEL_FAILURE` within a rolling 24-hour window — old history doesn't keep counting once
  outside that window). Both link straight to the Order Approvals / Cron Run Log grids.
- **Manual "Send Reminder Now" action on the Reorder Cycles grid**, closing half of the
  commerce-features ROADMAP.md gap where a reorder cycle's reminder could only ever fire from
  `Cron\SendReorderReminders`'s own lead-days/once-per-day schedule. New
  `Model\ReorderCycle\ReorderReminderSender` reuses the same collaborators the cron already does
  (template, `ordo_reorder_reminder_log` claim-before-send bookkeeping, consent gate,
  `TriggerOutcomeLogger` entry) so a manual send is indistinguishable from a cron-sent one in any
  report reading those tables afterward, and still writes the log row so the cron doesn't also
  send a second reminder later the same day. Still open: a one-click "build reorder cart" action.
- **Dedicated fields for the 4 campaign condition types that only ever accepted raw JSON.**
  `in_segment`/`not_in_segment` (segment picker), `loyalty_tier_at_least` (tier select), and
  `event_occurred` (event/SKU/within-days) now have the same dedicated, labeled fields in both
  `ordo_campaign_form.xml` and the Flow canvas (`Block\Adminhtml\Campaign\Edit\Flow`) that
  `ordo_segment_form.xml` already had for these types — previously a marketer building a campaign
  (as opposed to a segment) had to hand-type `{"segment_id": "3"}`-shaped JSON for any of these
  four, with the JSON textarea silently becoming `{}` on a typo. `nps_score_at_least` needed no
  new field — it reuses the existing "threshold" input `score_at_least` already has.
- **Mass actions on 5 more grids.** AdAudience, ContentBlock, FreeGiftOffer, and ScoreRule get
  the same Enable/Disable/Delete mass actions Campaign and Segment already have; WhatsAppTemplate
  gets mass-delete only (it has no plain "enabled" toggle to mass-set — see
  `Controller\Adminhtml\WhatsAppTemplate\MassDelete`'s own docblock). All five grids' own
  `selectionsColumn` checkboxes previously did nothing.
- **Admin action audit log now covers 5 more entities.** ContentBlock, FreeGiftOffer, ScoreRule,
  AdAudience, and WhatsAppTemplate saves are now recorded the same way Campaign/Segment saves
  already were. These five have no extracted SaveProcessor class, so each gets its own
  `Plugin\*\*ResourceAuditPlugin` around the entity's own `ResourceModel::save()` instead of a
  SaveProcessor-level plugin. `Model\AdminActionLog\Recorder` gained `hasLoggedInAdmin()` so the
  AdAudience plugin can skip recording `Cron\SyncAdAudiences`'s own periodic
  `last_sync_status` update — that save goes through the same resource with no admin session
  behind it, and would otherwise show up in the audit log misattributed as an admin action.
- **`fields` sparse-fieldset support for this module's REST list/read endpoints**, closing the
  API-docs ROADMAP.md gap. Magento core has shipped the parsing/filtering logic for this since
  ~2015 (`Magento\Framework\Webapi\Rest\Response\FieldsFilter`), but in this Magento version
  nothing actually calls it — no core plugin, controller, or `di.xml` wiring references
  `FieldsFilter` anywhere outside its own class and unit test, confirmed by grepping the full
  installed `vendor/magento` tree. So `?fields=...` was silently ignored on every
  `webapi.xml`-backed endpoint, this module's included, not just undocumented. New
  `Plugin\Webapi\SparseFieldsetPlugin`, an `afterProcess` plugin on
  `Magento\Framework\Webapi\ServiceOutputProcessor` scoped to `etc/webapi_rest/di.xml` (so
  SOAP/GraphQL/async requests are untouched) and to this module's own `Ordo\Automation\Api\*`
  service interfaces (not applied globally, to keep the blast radius limited to what's actually
  documented) — the same `afterProcess`-on-`ServiceOutputProcessor` pattern
  `Magento\Sales\Plugin\Webapi\OrderResponseNullKeysPlugin` already uses in core. Reuses core's
  own `FieldsFilter` rather than reimplementing the bracket/comma parsing. See `API.md` for a
  worked example against `GET /V1/ordo/campaigns`.

### Changed

- **Unit test coverage for the plain data/resource-model classes several recent features added**
  (`CampaignActionRetry`, `AdminActionLog`, `ProductFeed\ProductFeedRunLog`,
  `CampaignDispatchDeadLetter`, their resource models and collections, plus
  `Config\Source\EventType`/`ProductFeedRunLogStatus`) — flagged at 0% by Codecov since they
  shipped without their own dedicated test file, even though the features using them were
  otherwise tested end to end. No behavior change.
- **`Model\Campaign\ScheduledTriggerScanner` now batches its fire-state lookup.** `isDue()` used
  to call `ScheduledTriggerState::getState()` once per scheduled/recurring trigger inside the scan
  loop (one SELECT per trigger, every 5 minutes per `etc/crontab.xml`). `ScheduledTriggerState`
  gained `getStatesForCampaigns()`, fetching every relevant campaign's state in a single query
  up front; `matchesCronExpression()` also now reuses one `Magento\Cron\Model\Schedule` instance
  per scan instead of creating a new one via `cronScheduleFactory` on every recurring trigger
  checked.
- **`Cron\SyncAdAudiences` now checks ad-sharing consent for a whole segment in one query**,
  closing the last remaining ROADMAP.md item in this shape (the other five batch crons —
  `SendReorderReminders`, `SendWinBackEmails`, `SendCreditLimitAlerts`,
  `SendOfferExpiryReminders`, `SendAbandonedCartReminders` — already switched). Replaced the
  per-customer `ConsentManager::hasConsent()` call inside the sync loop with one
  `hasConsentForCustomers()` call before it, same pattern as the others — a 20k-customer ad
  audience used to run 20k separate `SELECT`s per configured audience, once a day.
- **`Model\Sms\TwilioSmsSender` now reuses one `Twilio\Rest\Client` instance** across `send()`
  calls instead of constructing a new one every time, rebuilding only if the API key/secret
  actually changed since the last call (credential rotation) — matters most for the long-lived
  queue consumer process (see AGENTS.md), which can send many messages without ever restarting.

- **Unified `ConditionGroupEvaluator`/`SegmentMemberResolver`'s duplicated AND/OR/nested-group
  tree-walk**, closing the campaign engine's remaining "second, independent implementation" gap
  noted when `ConditionGroupEvaluator` itself was first extracted (see this file's own earlier
  entry). `SegmentMemberResolver`'s `resolveList`/`resolveGroup`/`resolveOne` and
  `ConditionGroupEvaluator`'s `evaluateList`/`evaluateGroup`/`evaluateOne` were structurally
  identical — same AND-intersects/short-circuits, OR-unions/continues, empty-or-malformed-group-
  always-fails-closed shape — differing only in what a single leaf condition resolves to (a bool
  for a per-customer check vs. an `int[]` of matching customer ids for a set-level resolve). That
  one real difference is now the only thing either class still owns: a new
  `Model\Condition\GroupWalker` holds the shared tree-walk, driven by a new
  `GroupCombineStrategyInterface` with two implementations (`BooleanGroupCombineStrategy`,
  `SetGroupCombineStrategy`) that each capture exactly how their own domain combines/short-
  circuits/empties. Pure refactor — every existing `ConditionGroupEvaluatorTest`/
  `SegmentMemberResolverTest`/`SegmentMatcherTest`/`CampaignDispatcherTest` case still passes
  unchanged, plus new dedicated `GroupWalkerTest`/`BooleanGroupCombineStrategyTest`/
  `SetGroupCombineStrategyTest` coverage of the shared walk and each strategy directly.

### Added

- **Setup Guide — a first-run checklist**, closing the admin-platform ROADMAP.md "no setup
  wizard/guided first-run flow" gap. New read-only **Setup Guide** admin page
  (`ordo/setup/index`, `Block\Adminhtml\Setup\SetupWizardViewModel`) sequencing the real
  dependency order — configure a messaging channel (SMS/WhatsApp) → build a segment → build a
  campaign — each step's "done" state computed live from real data (channel credentials set,
  at least one segment/campaign exists) rather than a new persisted onboarding-progress table,
  since a checklist that only ever needs "has this actually happened yet" doesn't need a
  dismiss/skip state of its own. A dashboard banner links to it, and disappears once every step
  is done.
- **Admin action audit log for Campaign and Segment saves**, closing the first slice of the
  admin-platform ROADMAP.md "no audit log of admin actions" gap — narrowed to these two
  highest-value entities first, same "start narrow, extend mechanically later" pattern as the
  mass-action work before it. New `Model\AdminActionLog\Recorder`, backed by a new append-only
  `ordo_admin_action_log` table, records who (admin user id/username, denormalized so the log
  still reads correctly after the account is deleted), what (create/update), and which top-level
  fields changed (`name`/`enabled`/`condition_logic` — child rows like triggers/conditions/actions
  are always fully deleted-and-reinserted regardless of whether they changed, so diffing them
  would be pure noise) for every admin save. Hooked in via two new admin-scoped plugins
  (`Plugin\Campaign\CampaignSaveProcessorAuditPlugin`, `Plugin\Segment\SegmentSaveProcessorAuditPlugin`)
  wrapping `CampaignSaveProcessor`/`SegmentSaveProcessor::process()` — the first place in this
  module to read `Magento\Backend\Model\Auth\Session`. New read-only **Admin Action Log** admin
  grid (`ordo/adminactionlog/index`), linked from the dashboard's Diagnostics section. Every other
  admin-managed entity remains unaudited for now — see ROADMAP.md.
- **Rate limiting for the anonymous order-approval token endpoints**, closing the API.md gap
  where `Controller\Approval\{Approve,Reject}` were token-guarded but not throttled against
  brute-forcing a token guess. New `Model\Approval\ApprovalRateLimiter` — a bespoke cache-backed
  attempt counter keyed by token+IP (10 attempts per 15-minute window; Magento has no built-in
  webapi rate-limit mechanism to turn on instead, since these aren't `webapi.xml` service
  contracts) — checked first thing in both actions via a new shared
  `AbstractApprovalAction::enforceRateLimit()`, redirecting home with an error message instead of
  looking up the token at all once the cap is hit.
- **Flow canvas palette search/filter**, closing the first of the campaign-engine ROADMAP.md
  "Flow canvas UX" gaps — with ~20+ condition/action types across the three palette groups,
  scanning past everything that doesn't match got tedious. A new search input above the palette
  (`view/adminhtml/templates/campaign/flow.phtml`) filters items by label or raw type
  (case-insensitive substring match, `paletteItemMatchesQuery()`), auto-opening a `<details>`
  group that has a hit and hiding one that doesn't; clearing the query restores everything.
  Undo/redo, node duplication, and inline "send test" (building on the Template Test Send
  feature) remain open — see ROADMAP.md.
- **Product feed: multi-store support + a new admin health grid**, closing the commerce-features
  ROADMAP.md gap where the shopping feed was single-store with no admin visibility into
  generation health. `Model\ProductFeed\GoogleMerchantFeedGenerator::generate()` now takes a
  `$storeId` and scopes the product collection/price/currency/base-URL/config (title,
  description, enabled) to that store; `Cron\RefreshProductFeed` and the admin "Refresh Now"
  action both now loop every store instead of generating once for the whole install.
  `ordo_product_feed_cache`'s primary key widens to `(feed_code, store_id)` so each store gets its
  own cached row, and the public feed controller now serves the current request's own store's
  cached XML instead of always the same one. New append-only `ordo_product_feed_run_log` table
  (`Model\ProductFeed\ProductFeedRunLog`) records every generation attempt — success/error, item
  count, error message — per store, feeding a new read-only **Product Feed Health** admin grid
  (`ordo/productfeed/index`, linked from the dashboard's Diagnostics section) so a generation
  failure is no longer invisible without a raw DB query.
- **Campaign dispatch dead letters + persistent retry for failed scheduled-action resumes**,
  closing the campaign-engine ROADMAP.md gap where `CampaignDispatchConsumer` silently dropped
  anything it couldn't process and `Cron\RunScheduledCampaignActions` left a failed resume
  "marked executed and stayed failed" forever.
  - `CampaignDispatchConsumer::execute()` now catches an undecodable message or an exception
    `CampaignDispatcher::dispatch()` itself didn't already swallow, and persists it to a new
    `ordo_campaign_dispatch_dead_letter` table (trigger_event/raw message/error) instead of
    letting it propagate uncaught and vanish with only a framework-level error log. Nothing
    auto-reprocesses these yet — they exist so a broken dispatch is visible instead of silent.
  - `Cron\RunScheduledCampaignActions` now enqueues a persisted retry (new `Model\Campaign\
    ActionRetryQueue`, `ordo_campaign_action_retry` table) the first time a given resume fails,
    instead of only logging it. New `Cron\RetryFailedCampaignActions` (every 10 minutes)
    re-attempts due rows with exponential backoff (5min/10min/20min/... capped at 120min),
    claimed via the same atomic-conditional-UPDATE pattern `ResourceModel\Campaign\
    ScheduledAction::claim()` already uses, adapted for a row that gets retried more than once.
    A row still failing after 5 attempts is left in place as a permanent dead letter rather than
    retried forever. Note: this covers `resumeScheduledAction()` itself throwing (e.g. a DB
    error) — it does not yet cover a send that exhausts `SendRetrier`'s own 3 in-process
    retries, since that failure is already caught and logged to `ordo_message_log` before it
    would ever reach this cron; see ROADMAP.md.
- **Order approval escalation is now multi-level instead of a flat, single-recipient reminder
  loop.** `Cron/EscalateStalePendingApprovals.php` previously re-reminded the same
  customer-assigned `admin_email` up to a hardcoded `MAX_ESCALATIONS = 3` times and then left the
  order pending forever with no further action. It now supports a configurable escalation chain
  (Stores > Configuration > Ordo Automation > Order Approval): **Reminders to send before
  escalating to the next tier** (`getOrderApprovalEscalationMaxRemindersPerTier()`, default 3,
  replacing the old constant) and **Escalation chain** (`getOrderApprovalEscalationChainEmails()`,
  one email per line, empty by default). Once the current tier's reminder cap is reached, the next
  reminder goes to the first configured chain email instead (tier 1), then the second (tier 2), and
  so on; a new `escalation_tier` column on `ordo_order_approval` (smallint, default 0) tracks this,
  resetting `reminders_sent` to 0/1 each time it advances. Leaving the chain unconfigured keeps the
  exact original behavior — indefinite reminders to the same recipient, no schema/config change
  required for existing installs to see no difference.

### Changed

- **Centralized the admin CSS color tokens duplicated across `dashboard.css`, `segment-form.css`,
  `flow.css`, and `free-gift-offer-form.css` into one shared file.** New
  `view/adminhtml/web/css/_tokens.css` defines `:root` custom properties (`--ordo-color-primary`,
  `--ordo-color-accent`, `--ordo-color-accent-dark`, `--ordo-color-ink`, `--ordo-color-muted`,
  `--ordo-color-border`), loaded via a `<css src="Ordo_Automation::css/_tokens.css"/>` layout
  declaration ahead of each of the 4 files (this module's existing CSS-inclusion mechanism — no
  `@import` precedent existed to follow instead). Each token's value is the hex that was already
  the most-used one for that role across the 4 files (`#7c3aed` for primary purple: 11 occurrences
  vs. 1 each for `#4f46e5`/`#4338ca`; `#1b1f2a`, `#6b7180`, `#e4e7ee` for ink/muted/border, all
  already identical across files), so this is purely structural — no computed color changed
  anywhere.

### Corrected

- **ROADMAP.md's "Free Gift Offer never actually applies to a cart" audit finding was wrong.**
  That audit pass grepped only for `*FreeGiftOffer*`-named files and missed the real cart
  integration, which lives under different names: `Model/FreeGiftManagement.php` (the
  `FreeGiftManagementInterface` API — `getEligibility`/`selectGifts`), `Model/FreeGiftEligibility.php`,
  `Model/FreeGiftSelection.php`, and `Observer/TrimExcessFreeGifts.php` (drops gifts that no longer
  fit after the cart total drops). Fully wired (`etc/webapi.xml`, `etc/di.xml`) and already tested
  (`Test/Unit/Model/FreeGiftManagementTest.php`, `Test/Integration/FreeGiftManagementScenarioTest.php`,
  `Test/Api/FreeGiftApiTest.php`) — this was a complete, shipped feature the whole time. Removed
  from ROADMAP.md's audit findings and Tier 1 priority list.

### Added

- **New Order Approvals admin grid**, closing the commerce-features ROADMAP.md gap where the only
  way to browse/act on a pending order approval was the original decision email or the REST API —
  an admin who lost that email had no in-backend fallback. New read-only `ordo_order_approval`
  grid (reusing the existing `Model\ResourceModel\OrderApproval` repository/collection, already
  built for the REST API); a new `Ui\Component\Listing\Column\OrderApprovalActions` renders the
  same Approve/Reject links the original email carries for a still-pending row, by delegating to
  `OrderApprovalManagementInterface::getDecisionLinksById()` — the same service a headless client
  already uses for this — rather than re-deriving the token URL shape. New dedicated
  `Ordo_Automation::order_approval` ACL resource.
- **Campaign and Segment export**, closing half of the admin-platform ROADMAP.md gap where the
  only export capability anywhere in the module was GDPR customer-data export — nothing let a
  merchant back up a campaign/segment definition or move it between environments.
  `Controller\Adminhtml\Campaign\Export` and `Controller\Adminhtml\Segment\Export` (new "Export"
  row action on both grids, alongside Edit/Delete) each stream a JSON download of the full entity
  graph — for a campaign: triggers, conditions, and actions, in `sort_order`; for a segment:
  conditions, including nested `type === "group"` rows as-is (already the `{logic, conditions}`
  shape `SegmentSaveProcessor::normalizeGroupRow()` builds). Deliberately excludes every row's own
  `entity_id`/`campaign_id`/`segment_id` — only the parts that actually describe the definition
  are exported, since a future import would assign fresh ids anyway. Import itself is not part of
  this change — see ROADMAP.md.
- **Segment membership history**, closing the segmentation ROADMAP.md gap where
  `estimated_audience_size`/`audience_size_computed_at` only ever held the latest snapshot, so
  "how has this segment grown/shrunk over the last 3 months" wasn't answerable without external
  tracking. New append-only `ordo_segment_audience_size_history` table
  (`Model\Segment\SegmentAudienceSizeHistory`, FK `ON DELETE CASCADE` to `ordo_segment`);
  `SegmentAudienceSizeRecalculator::recalculateAll()` now appends one history row per segment on
  every pass, alongside its existing overwrite-in-place update to `ordo_segment` itself. No
  admin trend view yet — a natural follow-up once there is real history to show.
- **New "Template Test Send" admin page**, closing the communication-channels ROADMAP.md gap
  where there was no template preview or test-send anywhere in admin, for any channel — merchants
  routinely typo `{{var}}`/WhatsApp `{{1}}` placeholders and only discovered it once a real
  customer got the broken message. `Controller\Adminhtml\TemplateTestSend\Send` sends a real test
  message on Email/SMS/WhatsApp to whatever address/number is typed in, deliberately **not**
  reusing `Model\Campaign\Action\Send{Email,Sms,WhatsApp}::execute()` as-is — those gate on a real
  customer's consent/quiet-hours/frequency-cap state, which has no meaning for an explicit,
  admin-initiated test send. Instead it calls the same underlying provider abstractions
  (`TransportBuilder`/`SmsSenderInterface`/`WhatsAppSender`) directly, through the same
  `SendRetrier` for the actual network call, and returns the real caught exception's message on
  failure so a template author can see exactly what broke. Push is intentionally unsupported: a
  push notification has no "address" to test-send to outside a real, already-registered browser
  subscription.

- **Persisted cron-run log + admin grid**, closing the commerce-features ROADMAP.md gap where
  `Model\Cron\CronRunLogger` only ever wrote to `var/log` — "did today's escalation cron even
  run" was invisible without log-tailing. New `ordo_cron_run_log` table (`Model\Cron\CronRunLog`);
  `CronRunLogger::logFailure()`/`logSummary()` now persist the exact same formatted text they
  already send to the PSR logger, wrapped in its own try/catch so a DB hiccup persisting this line
  can never crash the calling cron mid-run. Deliberately no cron-name column and zero changes to
  any of the ~20 crons that construct this class — every existing call site already passes a
  fully descriptive message string, so the persisted row alone answers the same question the
  var/log line always did. New read-only "Cron Run Log" admin grid (linked from the dashboard)
  with a Level filter (`Config\Source\CronRunLogLevel`).

- **Consent audit trail**, closing the commerce-features ROADMAP.md gap where `SetConsent`
  overwrote the current state with no timestamped history — what most real GDPR audits actually
  ask for ("was this customer opted in for SMS on date X"). New append-only
  `ordo_customer_consent_log` table (`Model\CustomerConsentLog`); `ConsentManager::setConsent()`
  now writes a log row alongside its existing upsert into `ordo_customer_consent`, after that
  upsert succeeds — never before. `Model\Gdpr\CustomerDataTableProvider` (the single source of
  truth for every customer-keyed table) picked up the new table automatically, so GDPR
  erasure/export both already include it (`consent_history` export key) with no separate change
  needed. No new admin grid to browse this log yet — a natural follow-up once there's a concrete
  need to view it, not attempted here.

- **`send_sms`/`send_push` campaign actions can now include product recommendations as plain
  text**, closing the "product recommendations are effectively email-only" gap.
  `Model\Recommendation\ProductRecommendationRenderer` gained a `renderText()` method (one line
  per product, `"Name - $Price"`, no HTML) alongside its existing `renderHtml()`;
  `AddProductRecommendations` now writes both `recommended_products_html` (unchanged, for
  `send_email`) and a
  new `recommended_products_text` into the context. `send_sms`'s `message` and `send_push`'s
  `body` params now substitute the literal token `{{recommended_products_text}}` with that
  context value if present — a single, deliberately narrow token substitution, not a general
  templating engine. `send_whatsapp` is explicitly out of scope: its "params" are positional
  values filled into an already Meta-approved template, not free text a recommendation block could
  substitute into.

- **Campaign and Segment grids gained enable/disable/delete bulk actions**, closing the
  admin-platform ROADMAP.md gap where every listing's `selectionsColumn` checkboxes rendered but
  did nothing. New `<massaction>` block in `ordo_campaign_listing.xml`/`ordo_segment_listing.xml`
  wired to 3 new controllers per entity (`MassEnable`/`MassDisable`/`MassDelete`), each using the
  standard `Magento\Ui\Component\MassAction\Filter` + that entity's own CRUD collection (not the
  Grid collection used for display) — same pattern Magento core's own mass-action controllers use.
  Campaign's persist through `CampaignRepositoryInterface` (a real service contract, so its own
  per-trigger-event cache invalidation runs exactly as it does for a single save/delete); Segment
  has no repository yet, so its 3 controllers go through `SegmentResource` directly, the same way
  the existing single-segment `Save`/`Delete` controllers already do. The other 8 listing grids
  (ContentBlock, FreeGiftOffer, MessageLog, ReorderCycle, Rfm, ScoreRule, WhatsAppTemplate,
  AdAudience) still have no bulk actions — same mechanical pattern, a natural follow-up, not
  attempted here.

- **A visible warning when `order_total_gte`/`visitor_tag` is used inside a Segment**, closing the
  segmentation ROADMAP.md gap where their fail-closed semantics (correct — `Model\Segment\`
  `SegmentMemberResolver::resolveCondition()` returns `[]`, matching nobody, since both are
  per-event-context conditions with no meaning for a standing set-of-customers query) were
  invisible: an AND-segment using either one silently matched nobody with no explanation. A new
  disabled, static-text `event_only_warning` field (`ordo_segment_form.xml`, wired into every
  switcherConfig rule the same way `segment_id`/`tier` already are) surfaces the note for a
  top-level condition row; `segment-group-modal.js`'s `renderValueField()` renders the same
  warning text for a nested "group" row, since those aren't backed by ui-component fields at all.

- **WhatsApp Template Edit page now has a character-limit validation, live counter, and rendered
  preview for the Body Text field**, closing the communication-channels ROADMAP.md gap where a raw
  textarea with manual `{{1}}`/`{{2}}` placeholders had no feedback before a real (costly) Meta
  review submission. The field's UI-component validation gained a `max_text_length` rule (1024
  characters, matching Meta's own documented WhatsApp template body limit —
  `Block\Adminhtml\WhatsAppTemplate\BodyPreview::BODY_MAX_LENGTH`), and a new sibling panel
  (`whatsapp-template-body-preview.js`) shows a live `n / 1024 characters` counter (flagged once
  over the limit) plus the body text with every `{{N}}` placeholder substituted for a generic
  `[Sample value N]`, updated on every keystroke.

- **New Segment Overlap admin page**, closing the segmentation ROADMAP.md gap where there was no
  way to see "how many customers are in both Segment A and B" — useful for avoiding message
  fatigue from campaigns that unknowingly target overlapping audiences. A new
  `Controller\Adminhtml\Segment\Overlap` page (linked from a new dashboard card) lets an admin pick
  any two segments; `Controller\Adminhtml\Segment\OverlapCompute` (an AJAX endpoint following the
  same shape as the existing `Segment\AudienceSize` one) calls
  `SegmentMemberResolver::getMatchingCustomerIds()` once per segment and returns each segment's
  size plus the `array_intersect()`/`array_diff()`-derived intersection and unique-remainder
  counts — no new resolver logic needed, purely new UI + a thin controller.

- **Time-zone-aware campaign quiet hours**, closing the campaign engine's "No time-zone-aware
  quiet hours" gap. New `ordo_timezone` customer attribute (`AddCustomerTimezoneAttribute`, an
  IANA zone string, e.g. `Europe/Warsaw`) and a `quiet_hours` admin config section
  (enabled/start_hour/end_hour, opt-in and off by default). `Model\Campaign\CustomerTimezoneResolver`
  resolves a customer's timezone from that attribute, falling back to the store's configured
  `general/locale/timezone` when unset — nothing auto-detects a real timezone (no geo-IP/browser
  reporting), that's an explicit, named boundary. `Model\Campaign\QuietHoursCalculator` is pure
  hour-of-day window logic (handles overnight-wraparound windows like 21-8). New
  `Model\Campaign\QuietHoursGate`, called from every Send\* action right alongside the existing
  `FrequencyCapGate` — a send due during the customer's local quiet hours is deferred until they
  end instead of sending immediately, by reusing the exact `ordo_campaign_scheduled_action`
  mechanism `delay_minutes` actions already use (`CampaignDispatcher::deferActionUntil()`, a new
  public counterpart to the existing private `scheduleResume()`, sharing the same underlying
  write path). Because it's the same mechanism, `CampaignEntryGuard`'s pending-entry dedup and
  `Cron\RunScheduledCampaignActions`'s resume both apply to a deferred send automatically, with no
  extra code either side. `CampaignDispatcher::runOneAction()` now stamps the action's own
  `entity_id` into `$context['ordo_action_id']` — the one piece of plumbing a Send\* action needed
  to identify itself to the gate. Known limitation (same shape as `delay_minutes` inside split
  variants): a synthetic split-variant action has no real `ordo_campaign_action` row to defer
  against, so quiet hours don't apply to those — the gate proceeds with the send rather than
  silently dropping it.
- **Campaign entry dedup**, closing the campaign engine's "No campaign entry dedup" gap:
  `ordo_campaign_scheduled_action` gained a nullable `customer_id` column (denormalized from the
  dispatch context at `scheduleResume()` time, since the customer identity previously only lived
  inside the row's opaque JSON `context` blob) plus a `(campaign_id, customer_id, executed_at)`
  index. New `Model\Campaign\CampaignEntryGuard::hasPendingEntry()` queries for a still-unclaimed
  row via a new `Collection::addPendingForCampaignAndCustomerFilter()`, and is checked by
  `CampaignDispatcher::dispatch()`/`dispatchScheduledTrigger()` before entering a campaign from
  action index 0 — a customer already mid-flow (waiting on a `delay_minutes` resume) in that exact
  campaign is skipped for this dispatch instead of accumulating a second, independent action chain
  in parallel. Deliberately not a DB unique constraint (unlike this codebase's usual dedup
  pattern): a completed chain leaves behind a row with `executed_at` set, and a customer can
  legitimately re-enter the same campaign on a future, unrelated trigger — only *unexecuted* rows
  count as "still in-flight". `resumeScheduledAction()` itself remains unguarded, since it
  continues an already-entered chain rather than starting a new one.
- **Tier 4 scale-hardening fixes — now fully closed**: `GoogleAdsSyncClient::addOperations()` now
  chunks a segment's hashed emails into batches of 10,000 identifiers (Google Ads' documented
  per-request Customer Match limit) instead of sending the whole segment as a single, oversized
  (and rejected) `:addOperations` call — an empty segment now makes zero `:addOperations` calls
  instead of one no-op call. `CalculateReorderCycle`'s order-history query is now bounded to a
  730-day lookback (`MAX_LOOKBACK_DAYS`) instead of rescanning a store's entire historical order
  volume on every cron run. `GoogleMerchantFeedGenerator::generate()` now pages through the
  product collection 500 products at a time (`fetchProductsByPage()`) instead of loading the whole
  enabled/visible catalog into memory in a single query before rendering a single `<item>`.
  `RfmCalculator::getAllCustomerIds()`/`getAggregatesForAllCustomers()` now page through
  `customer_entity`/`sales_order` in 5,000-row chunks (`SCAN_PAGE_SIZE`) instead of a single
  unbounded `fetchCol()`/`fetchAll()` — the final in-memory id list/aggregate map is unchanged in
  shape (percentile ranking inherently needs the whole set at once), this only bounds each SQL
  round trip's size.
- **`event_occurred` admin form UI (behavioral segmentation, Phase 4)**, closing the ROADMAP.md
  Tier 3 "behavioral/event-based segmentation" item in full — `ordo_segment_form.xml` gained
  dedicated `event_type` (select, `Model\Config\Source\EventType`), `event_key` (optional SKU),
  and `within_days` fields, plus a new switcherConfig rule showing/hiding them (mechanical:
  every one of the existing 17 rules also gained 3 new hide-actions for these fields, same
  "switcherConfig has no else semantics" pattern already documented on the form). A marketer can
  now actually build "added product X to cart in the last 14 days" without touching the API/DB
  directly. `Model\Segment\SegmentSaveProcessor::DEDICATED_PARAM_FIELDS` gained the 3 new plain
  fields (no special JSON handling needed, unlike `split`'s `variants`). The nested-group inline
  editor (`segment-group-modal.js`) needed no change — an unlisted type in its `VALUE_FIELD_BY_TYPE`
  map already falls back to its "Advanced (JSON)" textarea, which is exactly right for a 3-field
  condition like this one.
- **`event_occurred` condition type (behavioral segmentation, Phase 2)**, closing the second phase
  of ROADMAP.md's Tier 3 "behavioral/event-based segmentation" item — usable in campaign triggers
  immediately; segment-form admin UI and `SegmentMemberResolver` bulk-membership wiring are later
  phases (the bulk case is actually already wired below, ahead of the form fields). Params:
  `{"event_type": "cart_add"|"wishlist_add", "event_key": "24-MB01" (optional), "within_days": 14}`.
  New `Model\Event\EventOccurredResolver` (per-customer `hasEventOccurred()` + bulk
  `getCustomerIdsWithEvent()`), mirroring `Model\Purchase\PurchasedProductResolver`'s own
  single-customer/whole-base pairing, queried live against `ordo_visitor_event` (populated by
  Phase 1's `TrackCartAdd`/`TrackWishlistAdd`). New `Model\Campaign\Condition\EventOccurred`
  (per-customer, wired into `ConditionPool` via `etc/di.xml`) and a new
  `SegmentMemberResolver::resolveEventOccurred()` case (set-level, for segment audience
  size/bulk actions). Caveat documented in code: `within_days` beyond
  `Cron\PruneVisitorEvents`'s retention window (default 7 days) silently stops matching pruned
  rows — not validated/capped in this pass.
- **Flow canvas UI for A/B/split testing**, closing Part A Phase 3 of the ROADMAP.md Tier 3 "A/B
  testing" item — the backend (Phase 2) already ran a `type = 'split'` action correctly, but a
  campaign could only get one via a direct API/DB row insertion; there was no way to actually
  build one in the admin UI. `Block\Adminhtml\Campaign\Edit\Flow::getActionTypes()` now appends
  the reserved `split` pseudo-type to the Flow canvas's own action type list (it's still
  deliberately not an `ActionPool` entry — `CampaignDispatcher::runSplit()` still intercepts it
  before that lookup), and `getFieldsConfig()['action']['split']` describes its one field
  (`variants`) with a new `type: 'variant_list'` marker. `campaign-flow-editor.js` gained a whole
  interactive sub-editor for it (`renderVariantEditor()`/`renderVariantBlock()`/
  `renderVariantActionRow()`) — add/remove variant, each with its own weight and a nested action
  list (a type `<select>` covering every real action type except `split` itself, plus a JSON
  params field per nested action) — serialized into one hidden `data-field="variants"` input kept
  in sync on every change, so `collectRows()` needs no changes of its own. Deliberately does NOT
  reuse the per-type dedicated-field rendering `renderFields()` gives top-level nodes for this
  nested editor: that would emit `data-field`-marked inputs nested inside the split node's own
  subtree, which `collectNodeFields()`'s deep `[data-field]` search would then incorrectly fold
  into the split action's own row. `Model\Campaign\CampaignSaveProcessor`'s
  `DEDICATED_PARAM_FIELDS` gained `variants` with special JSON-decode handling (every other
  dedicated field is a plain string) so the posted JSON lands in `params.variants` as a real
  array, not a JSON-string-inside-JSON. New label: `Model\Campaign\TypeLabels::ACTION_LABELS['split']`.
- **Cart-add/wishlist-add event tracking (behavioral segmentation, Phase 1 — event capture
  only)**, closing the first phase of ROADMAP.md's Tier 3 "behavioral/event-based segmentation"
  item. New `Observer\TrackCartAdd` (on `checkout_cart_product_add_after`) and
  `Observer\TrackWishlistAdd` (on `wishlist_product_add_after`) log `cart_add`/`wishlist_add` rows
  into the existing `ordo_visitor_event` table via `Model\VisitorEventLogger` — the same table
  `page_view`/`product_view`/`category_view` already populate, no schema change. Logged-in
  customers only for v1 (an anonymous cart-add has no campaign use case yet — there's no channel
  to message an anonymous visitor through), keyed by SKU (`event_key`), matching `purchased_sku`'s
  own identity choice. No condition type or admin UI yet to actually segment on this data — that's
  the next phase; this closes purely the "is anything captured at all" gap.
- **A/B/split testing on campaign actions (backend only, no Flow canvas UI yet)**, closing Part A
  Phase 2 of the ROADMAP.md Tier 3 "A/B testing" item. A `CampaignAction` row with `type = 'split'`
  carries `{"variants": [{"key": "a", "weight": 50, "actions": [...]}]}` in `params` — the same
  reserved-pseudo-type shape the `group` condition type already uses, not a new `ActionPool`
  entry or schema change. `Model\Campaign\SplitVariantSelector::selectVariant()` picks a variant
  deterministically per `(campaign_id, split_action_id, customer/visitor/email identity)` via a
  stable hash, so the same customer always lands in the same variant on a repeat dispatch; the
  chosen key is written into `$context['ordo_split_assignments']`, which survives a
  `delay_minutes` resume elsewhere in the chain (persisted in
  `ordo_campaign_scheduled_action.context`) without ever re-rolling. `CampaignDispatcher::runSplit()`
  builds synthetic (never-persisted) `CampaignAction` rows for the chosen variant's own action
  list and runs them through the existing `runActionsFrom()` pipeline, stamping
  `$context['ordo_split_variant']` so `Send*` actions attribute their `ordo_message_log` row to
  the right variant (populating the funnel's per-variant breakdown added in Phase 1). Known
  limitation: a variant's own actions can't have their own `delay_minutes` yet (no schema support
  for a synthetic action's scheduled-resume FK) — only top-level actions after a split can pause
  the chain. Campaigns using `split` are configurable for now only via direct API/DB row
  insertion, same carve-out `group` conditions already have — Flow canvas UI is Phase 3.
- **Per-campaign funnel analytics (sent → delivered → opened → clicked → converted)**, closing
  Part A Phase 1 of the ROADMAP.md Tier 3 "A/B testing + per-campaign funnel analytics" item
  (split/variant testing itself is Phase 2, still open). `ordo_message_log` gained nullable
  `campaign_id`/`variant` columns, populated via `CampaignDispatcher::runActionsFrom()`/
  `resumeScheduledAction()` stamping `$context['campaign_id']` before every action runs, read by
  `SendEmail`/`SendSms`/`SendWhatsApp`/`SendPush` and `FrequencyCapGate` and passed through to
  `Model\Sms\MessageLogWriter`. A new `ordo_message_log_event` table (via `MessageLogEvent`/
  `MessageLogEventWriter`) records `opened`/`clicked` events — `Controller\Email\StatusCallback`
  now handles SendGrid's `open`/`click` events (previously silently discarded) by writing a new
  event row rather than overwriting `ordo_message_log.status`, so an earlier `delivered` signal
  survives. A new `ordo_campaign_outcome_log` table + `Model\CampaignOutcomeLogger` (modeled on
  `Model\TriggerOutcomeLogger`) + `Observer\RecordCampaignOutcome` (on `sales_order_place_after`,
  same first-plausible-match attribution as `RecordTriggerOutcome`) track conversions —
  `MessageLogWriter::recordSent()` calls `CampaignOutcomeLogger::logSent()` whenever a send is
  campaign-attributed. `Model\CampaignFunnelStats` composes both sources into a funnel view,
  rendered on each campaign's edit page (`Block\Adminhtml\Campaign\FunnelViewModel` +
  `campaign/funnel.phtml`) and summarized as one new dashboard card
  (`DashboardViewModel::getCampaignFunnelSummary()`) — no new menu item, per the existing flat-menu
  convention.
- **Flow canvas UI for the "Scheduled Date/Time"/"Recurring Schedule" trigger types**, closing the
  ROADMAP.md Tier 0 item. `Block\Adminhtml\Campaign\Edit\Flow::getFieldsConfig()` now has a
  `'trigger'` entry (a `scheduled_at` datetime input, a `cron_expression` text input for
  `recurring_schedule`), and `campaign-flow-editor.js` renders/collects them the same way
  condition/action nodes already do — `triggerNodeHtml()` gained the same `data-params` +
  `.ordo-flow-fields` shape `editableNodeHtml()` uses, `bindNode()` no longer early-returns for
  trigger nodes, and `collectRows('trigger')` now reads a row's dedicated fields instead of only
  its `trigger_event`. The backend (`ScheduledTriggerScanner`/`DispatchScheduledCampaignTriggers`)
  and `CampaignSaveProcessor::DEDICATED_PARAM_FIELDS` already supported both fields; picking either
  trigger type in admin previously saved a trigger that could never become due, since there was no
  way to type in the date/cron expression.
- **Cross-channel frequency cap for campaign sends**, closing the ROADMAP.md Tier 3 "unified
  suppression/frequency capping across all channels" item. New `Model\Campaign\FrequencyCapManager::hasCapacity()`
  - opt-in (disabled by default), counts `ordo_message_log` rows across Email/SMS/WhatsApp/Push
  combined for a configurable rolling window (default: max 5 messages / 24h), since the point is
  capping total contact volume, not per-channel volume. Checked in
  `SendEmail`/`SendSms`/`SendWhatsApp`/`SendPush` right after the existing consent check; a
  customer over the cap is skipped and recorded as a new `MessageLog::STATUS_SUPPRESSED` outcome
  (distinct from `opted_out` - they didn't withdraw consent, they're just over the volume cap for
  now). New config: Stores > Configuration > Ordo Automation > Frequency Cap (cross-channel).
- **`not_in_segment` condition type** — the exclusion counterpart to `in_segment` ("customers in A
  but NOT in B"), closing the ROADMAP.md Tier 1 "segment exclusion operator" item. New
  `Model\Campaign\Condition\NotInSegment` (per-customer, shared by Campaign conditions and
  `SegmentMatcher` via `ConditionPool`) and `Model\Segment\SegmentMemberResolver::resolveNotInSegment()`
  (set-level, for bulk actions/audience size — the full customer universe minus the target
  segment's members). Both fail closed on a self-referencing cycle rather than matching everyone.
  Picked up automatically by the admin Type dropdown (`Model\Config\Source\ConditionType` reads
  `ConditionPool`).
- **On-demand "Recalculate Now" for Reorder Cycle**, closing the ROADMAP.md Tier 2 inconsistency
  with segments' own on-demand refresh. `Controller\Adminhtml\ReorderCycle\RecalculateNow` mirrors
  `Controller\Adminhtml\ProductFeed\RefreshNow`'s existing pattern; `Cron\CalculateReorderCycle::execute()`
  now returns the processed count (was `void`) so the controller can report it.
- **Retry/backoff for failed channel sends**, closing the ROADMAP.md Tier 1 item. New
  `Model\Campaign\Action\SendRetrier` retries the actual provider call (SMTP send, Twilio/Graph
  API/push HTTP call) up to 3 times with exponential backoff, used by
  `SendEmail`/`SendSms`/`SendWhatsApp`/`SendPush`. Excludes exceptions that mean "this destination
  is permanently invalid" (SMS opt-out, dead push subscription) from the retry via an optional
  `shouldRetry` predicate — those fail fast on the first attempt instead. Covers the in-process
  retry case only; `Cron\RunScheduledCampaignActions.php`'s cross-cron retry-queue gap remains open.
- **Nested AND/OR condition groups for Segment and Campaign conditions**, closing the
  ROADMAP.md "Segment/Campaign condition builder follow-ups" item (the "Bulk actions" mis-grouping
  sub-item is covered separately below). A reserved `'group'` pseudo-type holds its own nested
  `{"logic": "all"|"any", "conditions": [...]}` blob (one level of nesting), matched by
  `SegmentMemberResolver`/`CampaignDispatcher` recursing into `resolveGroup()`, and built in the
  admin UI by `segment-group-modal.js` (inline, not an actual modal despite the filename — nested
  `dynamicRows` didn't work, see its own docblock). Covered by
  `Test/Mftf/Test/AdminCreateSegmentWithNestedGroupConditionTest`.
- **Estimated audience size for segments**, closing the ROADMAP.md follow-up. Two parts:
  - `ordo_segment.estimated_audience_size`/`audience_size_computed_at` (new columns) back a
    grid column pair, refreshed every 15 minutes by
    `Cron\RecalculateSegmentAudienceSizes`/`Model\Segment\SegmentAudienceSizeRecalculator` for
    every segment at once — a cached snapshot rather than a live per-row resolve, since the grid
    can list many segments at a time and `SegmentMemberResolver` runs real aggregate queries per
    condition.
  - The segment edit page gets its own live, on-demand counter
    (`Block`/`Controller\Adminhtml\Segment\AudienceSize`, `segment-audience-size.js`) that
    re-resolves the segment's saved conditions via the same `SegmentMemberResolver` on an
    explicit refresh click — exact rather than a snapshot, cheap enough for one segment in view.

### Changed

- **`resumeScheduledAction()` no longer loads and linear-scans every action in a campaign to find
  the one row it's resuming**, closing the campaign engine's "loads and materializes *all* of a
  campaign's actions just to find one row's index" audit finding. It now runs one small extra
  query first (`campaign_id` + `entity_id` filter, `getFirstItem()`) to get just the resume row's
  own `sort_order`, then filters the main `ordo_campaign_action` query to `sort_order >=` that
  value instead of the whole campaign — actions that already ran before the resume point are never
  loaded at all this time around, rather than being fetched and then discarded by the scan. Same
  behavior otherwise: `runActionsFrom()` still gets the full ordered remainder from the resume
  point onward.
- **`CampaignRepository::save()`/`delete()` now flush per-trigger-event cache tags instead of one
  flat tag**, closing the campaign engine's "thrashes and reverts to a full DB scan far more than
  necessary" gap. `CampaignDispatcher::campaignIdsForTrigger()`'s cached lookup used to be tagged
  only with the flat `CampaignDispatcher::CACHE_TAG`, so saving or deleting *any* campaign flushed
  *every* trigger event's cached lookup, even ones the saved campaign has nothing to do with — on
  an install with many campaigns edited frequently, this thrashed the whole cache far more than
  necessary. Each cached entry is now also tagged with a new
  tag built from the now-public `CampaignDispatcher::CACHE_KEY_PREFIX . $triggerEvent`
  (`ordo_campaign_trigger_{$triggerEvent}`),
  and `CampaignRepository` reads the saved/deleted campaign's own `ordo_campaign_trigger` rows
  before AND after the write, unions the two trigger-event sets (covering a trigger event added
  and removed in the same save), and flushes only those tags. The flat tag is still stamped on
  every cache entry too, so `CampaignTriggerRepository`, `Controller\Adminhtml\Campaign\Delete`,
  and `Campaign\CampaignSaveProcessor` — which still flush it wholesale — keep invalidating
  everything they always did; only `CampaignRepository`'s own save/delete path got narrower.
- **`Block\Adminhtml\Dashboard\DashboardViewModel` now caches its five `->getSize()` collection
  counts** (total/enabled campaign count, reorder cycle count, free gift offer count, and
  per-trigger campaign count) behind a new `cachedCount()` helper backed by
  `Magento\Framework\App\CacheInterface`, 60-second TTL per key (`ordo_dashboard_count_*`) —
  closing the "4+ separate uncached COUNT queries on every page load" half of the dashboard
  ROADMAP.md item; the drill-down half of that item is still open.
- **`Cron/CalculateReorderCycle::execute()` now estimates the reorder interval as a median of the
  per-SKU order-to-order gaps instead of a plain arithmetic mean**, closing the ROADMAP.md gap
  where a single anomalous gap (a customer pausing for months, or a one-off bulk restock that
  skips several normal cycles) skewed the whole prediction disproportionately, since a mean has no
  resistance to outliers. No new dependency — sorts the (already-in-memory) interval list and
  takes the middle value, or the average of the two middle values for an even count. The `< 1`
  same-day-purchase skip, `MIN_ORDERS_TO_DETECT_PATTERN`, and `upsertCycle()` call are unchanged.
- **SendGrid webhook status updates are now rank-based instead of last-write-wins**, closing the
  "no ordering/idempotency guard against provider redelivery" gap: `Controller\Email\StatusCallback`
  has no per-event timestamp column to compare against, and SendGrid's account-wide Event Webhook
  can redeliver events out of order, so a late-arriving redelivered `delivered` event used to be
  able to regress an already-`bounced`/`failed`/`opted_out` message's status backward. A new
  `STATUS_RANK` precedence table (`sent` < `delivered` < the three terminal outcomes, which rank
  equal to each other) plus a small `isStatusDowngrade()` helper now make `applyStatus()` skip
  (and log) any incoming status that ranks below the log row's current one, while a same-or-higher
  rank — including the normal in-order `sent` → `delivered` → `bounced` sequence — still updates as
  before.
- **Separated 4 admin screens from the broader ACL resources they were incorrectly reusing**,
  closing the ROADMAP.md "ACL resources are shared across functionally distinct screens" finding.
  Message Log, Reorder Cycles (index + recalculate-now), and Product Feed refresh no longer gate
  on `Ordo_Automation::campaigns`; RFM no longer gates on `Ordo_Automation::segments`. Each now has
  its own dedicated `etc/acl.xml` resource: `Ordo_Automation::message_log`,
  `Ordo_Automation::reorder_cycle`, `Ordo_Automation::product_feed`, `Ordo_Automation::rfm`.
  **Behavior change, not a silent no-op**: any existing custom admin role granted only the
  broader `campaigns` or `segments` resource will lose access to these 4 screens until an admin
  explicitly re-grants the corresponding new resource.
- **Unified `CampaignDispatcher`/`SegmentMatcher`'s duplicated AND/OR/nested-group condition
  evaluator**, closing the campaign engine's "second, independent implementation" gap. Both
  `evaluateList`/`evaluateOne`/`evaluateGroup`/`asStringKeyedArray` were textually identical
  (down to comments) in each class — now extracted into a new
  `Model\Condition\ConditionGroupEvaluator`, injected into both. A pre-extraction audit found no
  accidental drift between the two: they already agreed on every tested case except one
  deliberate, documented asymmetry (a campaign with zero top-level conditions fires
  unconditionally; a segment with zero conditions never matches), which each caller still applies
  itself before ever delegating to the shared evaluator — pure refactor, no behavior change.
  `Model\Segment\SegmentMemberResolver`'s own separate, third (set-level, `int[]`-returning)
  reimplementation of the same group-walk shape is a distinct, bigger unification question, not
  attempted here.
- **SendGrid webhook `unsubscribe`/`spamreport`/`group_unsubscribe` now record a real consent
  opt-out**, closing the ROADMAP.md Tier 1 item. These three used to fall into the "unhandled,
  silently skipped" bucket — a one-click unsubscribe or spam complaint from the recipient's own
  mailbox provider never reached `ConsentManager`, so `send_email` kept mailing someone who had, in
  every real sense, opted out. Mapped to `MessageLog::STATUS_OPTED_OUT` and, when the log row has
  a known `customer_id`, calls `ConsentManager::setConsent(..., ConsentChannel::Email, false, ...)`.
- **Unsaved-changes warning on the "Estimated Audience Size" refresh panel**, closing the
  ROADMAP.md Tier 2 item. The count this panel shows is always resolved from the segment's *saved*
  conditions, so an admin who edits a condition then clicks Refresh without saving first used to
  see a live-looking number that actually still reflected the old, saved definition. Any
  input/change event anywhere on the page outside this panel (and the unrelated bulk-actions
  panel) now marks the page dirty and shows a warning next to the count.
- **"Bulk actions on current members" no longer reads as one continuous step with the segment's
  condition builder**, closing the ROADMAP.md mis-grouping follow-up. `bulkactions.phtml`'s panel
  is now a native `<details>`/`<summary>` (collapsed by default, no JS needed for the
  expand/collapse itself), visually separated with a red top border and extra margin, and its
  `+`/`-` toggle icon reinforces that it's a distinct, deliberate action rather than the next
  field in the form above it.
- **Mutation testing is now blocking**, closing the ROADMAP.md follow-up. 5 consecutive CI runs
  across main and feature branches all landed at the identical 4943/7043 killed+errored+timed-out
  mutants (~70.2% MSI, `coveredMsi` the same since `Not Covered` is 0) — a stable baseline, not
  noise. `infection.json5`'s `minMsi`/`minCoveredMsi` set to 70 (a couple points under that
  baseline, so ordinary mutant-selection variance across runs doesn't fail a PR with no real
  regression); `coverage.yml`'s `mutation-testing` job no longer has `continue-on-error`, and
  `main`'s required status checks now include it.
- `.github/workflows/coverage.yml`: PHP and JS coverage used to run sequentially as two halves
  of one `coverage` job, gating the PR check on their combined runtime. Split into parallel
  `php-coverage` / `js-coverage` jobs, plus a `sonar` job that `needs` both and downloads their
  `clover.xml`/`lcov.info` artifacts to run the scan. `mutation-testing` was already a separate,
  parallel job.
- `main` branch protection now requires `unit-tests`, `static-analysis`, `rector`,
  `coding-standard`, `php-coverage`, `js-coverage`, and `sonar` to pass (`mutation-testing`
  stays non-blocking, `continue-on-error: true`); `allow_auto_merge` and
  `delete_branch_on_merge` are on. See AGENTS.md's "PRs auto-merge once CI is green" for the
  workflow this enables.

### Fixed

- `Cron\TagInactiveCustomers`'s untag pass used `in_array()` against a plain PHP array inside a
  loop, effectively O(n²) after a big win-back wave untags most of the inactive population.
  Closes the ROADMAP.md Tier 2 item — flipped into a lookup set once before the loop instead.
- `Test/js/free-gift-offer-form.test.js`'s `sleep()` test asserted `Date.now() - start >= 10`,
  which depends on real wall-clock timing and was flaky on a loaded CI runner (failed at least
  once in CI). Rewritten to stub `setTimeout` and assert the actual contract instead: `sleep()`
  schedules a callback with the given delay, and its promise resolves only once that callback
  fires — no dependency on real elapsed time.
- `AdminCreateSegmentWithNestedGroupConditionTest`'s `dontSeeElement` used a bare CSS class
  selector (`.ordo-group-manage-button`), which routes Codeception's WebDriver module through
  Selenium's native "class name" locator strategy — that strategy threw `MalformedLocatorException`
  on this CI's driver/Selenium combination even though the class name itself was syntactically
  valid. Fixed by rewriting the selector as `[class~='ordo-group-manage-button']`, an attribute
  selector that forces the CSS selector engine instead. Verified locally against a live
  Magento/Selenium stack (`vendor/bin/mftf run:test AdminCreateSegmentWithNestedGroupConditionTest`
  now passes).
- `send_push` was missing from `Block\Adminhtml\Campaign\Edit\Flow::getFieldsConfig()` and
  `Model\Campaign\TypeLabels` — the action itself worked end to end (confirmed against a real
  browser subscription and a real push service delivery), but the Flow canvas editor had no
  dedicated title/body/url fields for it, only the generic JSON fallback every unlisted type gets.
- The Flow canvas's connection arrowheads (`campaign-flow-editor.js`'s injected SVG `<marker>`)
  rendered detached from, and misaligned with, the connection line — `markerUnits` defaulted to
  `strokeWidth`, which Drawflow's connection paths don't set consistently, so the marker's actual
  rendered size (and therefore its position relative to the path's endpoint) varied per
  connection. Fixed with `markerUnits="userSpaceOnUse"` and an explicit absolute size.
- **SSRF via a customer-controlled Web Push `endpoint`** — `Controller\Track\RegisterPushSubscription`
  persisted whatever URL a client supplied with zero validation, and `Model\Push\PushSender` later made a
  real server-side HTTP request to it (carrying a VAPID `Authorization` header) on every subsequent
  `send_push` campaign send — an attacker could register an internal-only host (e.g. a cloud metadata
  endpoint) as their "push subscription" and have the server request it later. Fixed with
  `Model\Push\PushEndpointValidator` (HTTPS-only, rejects private/loopback/link-local IP ranges after
  resolving the hostname), enforced both at registration and again immediately before every send (defends
  against DNS rebinding between the two).
- **Push-subscription hijack via CSRF for logged-in customers** — `RegisterPushSubscription` disabled CSRF
  entirely, matching `Controller\Track\Event`'s own anonymous-analytics trust model, but unlike `Event` it
  binds an attacker-supplied endpoint/keys to a real, authenticated `customer_id` — a cross-site page could
  register its own device against a logged-in victim's account, then receive every personalized `send_push`
  campaign (cart reminders, discount codes) meant for that customer. Fixed by requiring the request's
  Origin (falling back to Referer) to match this site's own host whenever a customer is logged in;
  anonymous registrations are unaffected.
- Response bodies from arbitrary (customer-controlled) push endpoints no longer land verbatim in this
  module's own logs on a failed send — capped to 200 characters, reducing the information-disclosure
  amplification the SSRF issue above would otherwise have had.
- Unbounded Web Push subscription growth — `PushSubscriptionManager::register()` now caps each
  customer/visitor at 20 registered devices, evicting the least-recently-active one on overflow.
- A race between two concurrent `register()` calls for the same brand-new push endpoint (e.g. a service
  worker's own `pushsubscriptionchange` firing at the same moment `tracker.js`'s `subscribeToPush()`
  resolves) surfaced an unhandled unique-constraint error instead of the second call cleanly updating the
  row the first one just inserted.
- `push-sw.js`'s `pushsubscriptionchange` handler did nothing when the browser omitted
  `event.newSubscription` (observed on both Chrome and Firefox even when a replacement genuinely is
  needed) — it now re-subscribes itself using the old subscription's own options, per spec.
- `Controller\Track\PushServiceWorker` returned an empty `200 application/javascript` body instead of a
  `404` when the underlying file was missing, silently registering a no-op service worker.
- **N+1 query patterns found via a performance audit**, each fixed with a batch method mirroring
  `CreditLimitCalculator::getUsedCreditForCustomers()`'s existing shape:
  - `ConsentManager::hasConsentForCustomers()` (new) — one query per cron run instead of one `hasConsent()`
    call per candidate, used by `SendAbandonedCartReminders`, `SendCreditLimitAlerts`,
    `SendOfferExpiryReminders`, `SendReorderReminders`, and `SendWinBackEmails`.
  - `CustomerTagManager::getCustomerIdsWithTagFromSet()` (new) — same shape for tag-membership checks in
    `TagInactiveCustomers` and `SendWinBackEmails`.
  - `SalesRepEmailContext::getForLoadedCustomer()` (new) — skips a redundant second EAV load in
    `SendCreditLimitAlerts`/`SendOfferExpiryReminders`/`SendReorderReminders`, which already have the
    customer loaded by the time they build the email's sales-rep signature block.
  - `EscalateStalePendingApprovals` now batch-loads every stale approval's order in one `IN (...)` query
    instead of one query per approval.

### Changed

- Admin UX, Phases 1-2 of the "become the best-in-market admin experience" initiative
  (see ROADMAP.md history / git log for the full rationale):
  - Dashboard's 13 nav cards regrouped from one flat list into merchant-goal-oriented sections
    (Campaigns & Automation / Audience & Targeting / Channels & Content / Compliance & Settings),
    with Reorder Cycles and Message Log — the two genuinely bare engine-diagnostic screens —
    demoted into a visually distinct "Diagnostics" group instead of competing for attention.
  - Reorder Cycles now resolves customer name/email and product name (no EAV join needed —
    sourced from `sales_order_item.name`), and adds a real outcome column: reminders sent, last
    sent, and whether a reminder actually led to a reorder (from `ordo_reorder_reminder_log`'s
    own `reacted` flag) — turning a raw diagnostic dump into a report that shows whether the
    automation is actually working.
  - Message Log now resolves `customer_id` to a real name/email.
  - RFM Report gained a "Qualifies For" column showing which of the merchant's own enabled
    segments each customer's current RFM standing qualifies them for, turning the report into
    a lead-in to action instead of a dead-end number.
  - Every standalone admin screen (all 10 listing pages plus GDPR/Consent and Campaign
    Calendar) now has a "Back to Dashboard" link/button — previously the only way back from a
    page reached via a dashboard card was the browser's own back button, since this module has
    a single flat admin menu entry rather than a menu tree.
  - Dashboard's disabled "Shopping feed" state got a real empty-state treatment and a button
    into Configuration instead of a bare sentence.
  - GDPR/Consent and Campaign Calendar's visual style unified with the rest of the module (same
    toolbar-bar "Back to Dashboard" look, same card/badge language) instead of bare default
    Magento admin markup.
- Admin UX, Phases 3-4 of the same initiative (completes it):
  - Every listing screen gets a real in-context intro (what it is, why it exists, what to do
    here), plus a guided first-run empty state with a "create your first X" call to action on
    all 7 CRUD listings (Campaigns, Free Gift Offers, Segments, Score Rules, Content Blocks,
    WhatsApp Templates, Ad Audiences) instead of a bare "We couldn't find any records."
  - Dashboard's response-rate column and loyalty tiers now use functional color (status badges,
    tier-colored dots) instead of flat monochrome numbers.
  - Flow editor's Triggers/Conditions/Actions palette is now collapsible, with each group and
    item color-coded to match that kind's own Flow-canvas node color.
  - Flow canvas connection curves no longer balloon into a large loop when nodes are placed
    close together (Drawflow's curvature tuned down from its 0.5 default).
  - Native campaign edit form's Triggers/Conditions/Actions dynamicRows tables get real styling
    (card border, zebra striping, monospace JSON textarea, brand-purple "Add" buttons) instead
    of stock unthemed Magento admin markup.
- Extracted `Model\Http\JsonApiClient` (POST JSON, check status, decode JSON response) out of
  `GoogleAdsSyncClient`, `MetaSyncClient`, and `WhatsAppSender`, which each had an identical, independently
  hand-rolled copy of that same HTTP-mechanics shape. Each class keeps its own request-building and
  response-interpreting logic (that genuinely differs per API); only the duplicated boilerplate underneath
  moved. `Model\Push\PushSender` was deliberately left as-is — its pre-encrypted binary payload doesn't fit
  a "postJson" abstraction.

### Added

- Web Push notifications — a full third messaging channel (`send_push` campaign action), closing the
  ROADMAP.md "Push notifications" gap. No vendor web-push library: real browser/OS notifications via RFC 8291
  (Message Encryption for Web Push) and RFC 8292 (VAPID), implemented by hand on top of PHP's own `openssl_*`
  functions (P-256 ECDH via `openssl_pkey_derive`, HKDF via `hash_hmac`, AES-128-GCM via `openssl_encrypt`) —
  the same no-SDK stance this module already takes for Twilio/Meta/Google/SendGrid, extended here to
  asymmetric crypto rather than just HMAC signature verification.
  - `Model\Push\Der` — a minimal hand-rolled ASN.1 DER encoder/parser turning the raw EC points/scalars every
    part of this feature deals with (browser subscription keys, this module's own stored VAPID keys, ECDSA
    signatures) into something `openssl_pkey_get_public()`/`openssl_pkey_get_private()`/`openssl_sign()`
    accept, and back — every length is computed from actual content, never a hardcoded byte-offset table.
  - `Model\Push\WebPushCrypto` — the RFC 8291/8188 encryption pipeline itself (ephemeral ECDH, two-stage HKDF,
    single-record `aes128gcm` framing). Verified by `WebPushCryptoTest`, which round-trips a real `encrypt()`
    call against an independent, from-scratch reimplementation of the *receiving* side of the same RFCs,
    rather than trusting the implementation's own internal consistency.
  - `Model\Push\VapidTokenBuilder` — builds the `Authorization: vapid t=<JWT>, k=<key>` header (RFC 8292),
    including converting `openssl_sign()`'s DER ECDSA signature into JWS's required raw `r || s` format.
  - New `ordo_push_subscription` table + `Model\Push\PushSubscriptionManager` — one row per browser/device
    (a customer can have several), upserted by `endpoint_hash` so a browser silently rotating its own
    subscription updates the existing row instead of accumulating duplicates. Keyed by `customer_id` OR
    `visitor_id`, same anonymous-then-stitched shape as `ordo_visitor_tag`/`ordo_pending_popup` —
    `Observer\StitchVisitorIdentity` now also backfills `customer_id` onto pre-login subscriptions on login.
  - `Controller\Track\RegisterPushSubscription`/`UnregisterPushSubscription` — public endpoints `tracker.js`
    (and `push-sw.js`'s own `pushsubscriptionchange` handler) call to register/remove a subscription.
  - `Controller\Track\PushServiceWorker` — serves `view/frontend/web/js/push-sw.js` from a plain, unversioned
    controller URL with a `Service-Worker-Allowed: /` response header, instead of Magento's usual deep
    `/static/version.../frontend/...` static asset path, which would otherwise limit the service worker's
    scope to that same deep path and make it unable to control real storefront pages at all.
  - `Model\Campaign\Action\SendPush` — same skeleton as `send_sms`/`send_whatsapp` (consent gate via the
    already-existing, previously-unused `ConsentChannel::Push`, `MessageLogWriter` into the shared
    `ordo_message_log`), but sends to every one of a customer's registered devices rather than a single
    phone number, and deletes a subscription outright (`SubscriptionGoneException`) on an HTTP 404/410 from
    the push service instead of just logging a failure.
  - New CLI command `bin/magento ordo:push:vapid:generate` — an admin has no other reasonable way to produce
    a VAPID key pair in the exact base64url-encoded raw-EC-point/scalar format the config fields need.
  - New "Push Notifications (Web Push)" config section (VAPID public/private key, contact subject).

- WhatsApp Business Platform integration (Meta Cloud API v20.0) — a full second messaging channel alongside
  the existing `send_sms`. Not "same API, `whatsapp:` prefix": outside a 24-hour customer-service window
  (which is most campaign sends), Meta only allows a pre-approved message template, so this ships:
  - A new admin CRUD entity, WhatsApp Templates (`admin/ordo/whatsapptemplate`), tracking each template
    through Meta's own approval lifecycle (`Model/WhatsAppTemplate::STATUS_DRAFT/PENDING/APPROVED/REJECTED/
    DISABLED`) — `SubmitForReview` registers a draft with Meta (`Model/WhatsApp/WhatsAppTemplateClient`,
    plain `Curl`, no vendor SDK, same pattern as `GoogleAdsSyncClient`/`MetaSyncClient`), `RefreshStatus`
    polls Meta for the current status, and editing an already-submitted template's body text resets it back
    to draft (same rule Meta's own template editor applies, since the old submission no longer matches).
  - A new `send_whatsapp` campaign action (`Model/Campaign/Action/SendWhatsApp`) — always sends a template
    message (never free-form text, since a campaign dispatch has no reliable way to know a 24h window is
    open for a given recipient), picking an APPROVED template and filling its `{{1}}, {{2}}, ...`
    placeholders from a comma-separated `params` field. Reuses the existing `ordo_sms_phone` customer
    attribute (one phone number serving both channels), `ConsentManager` (new `CHANNEL_WHATSAPP`), and the
    channel-generic `ordo_message_log`/`MessageLogWriter` already shared by sms/email.
  - `Controller\WhatsApp\Webhook` — a single public endpoint handling both halves of Meta's real webhook
    contract: the one-time GET subscription handshake, and POST event delivery (signature-verified via
    `X-Hub-Signature-256`/HMAC-SHA256, `Model/WhatsApp/WhatsAppSignatureValidator`) carrying either message
    delivery-status updates (correlated to `ordo_message_log` by provider message id) or template
    approval-status updates (correlated to `ordo_whatsapp_template` by Meta's own template id) — the same
    "unauthenticated, signature-verified, single registered URL" shape as `Controller\Sms\StatusCallback`/
    `Controller\Email\StatusCallback`.
  - New config section `Stores > Ordo Automation > WhatsApp (Meta Cloud API)`: enable flag, access token,
    app secret, webhook verify token (all encrypted), phone number id, business account id.
  - Not yet exercised against a real Meta/WhatsApp Business Account end to end — see ROADMAP.md.
- Campaign calendar view (`admin/ordo/campaign/calendar`) — every campaign's trigger(s) and action-chain
  timing (cumulative offset, not raw per-step `delay_minutes`) in one place.
- Dedicated admin fields for the 6 RFM-based campaign conditions (`days`/`count`/`percentile`), replacing the
  raw "Params (JSON)" fallback.
- MFTF coverage for the reminder/alert crons (`lifecycle` group): `TagInactiveCustomers`/`SendWinBackEmails`,
  `SendCreditLimitAlerts`, `SendSalesRepDigest`.
- `Test/Integration/CampaignDispatchLoadTest.php` — load/soak test for campaign dispatch (200 campaigns/trigger,
  600-row scheduled-action backlog).
- Message Log admin grid (`Controller/Adminhtml/MessageLog/Index.php`) over `ordo_message_log`.
- E.164 validation for `ordo_sms_phone` before a `send_sms` action spends a Twilio API call.
- On-site product recommendation content block (`recommendations` type) — reuses the same
  `ProductRecommender`/`ProductRecommendationRenderer` pair `add_product_recommendations` already uses for
  email, embeddable anywhere via a new `Block\Frontend\ContentBlock\Render` (resolves a content block by its
  `identifier`), registered as a real Magento widget (`etc/widget.xml`, id `ordo_content_block`) so it's usable
  from any CMS block/page via the `{{widget}}` directive (including the CMS WYSIWYG's own "Insert Widget"
  dialog, currently unverified end-to-end - see `Render.php`'s own docblock) or, the real proven mechanism,
  a plain layout XML file targeting a CMS page's own `cms_page_view_id_{identifier}` handle (`Magento\Cms\
  Helper\Page`'s own convention). `ProducerInterface::render()` gained an optional `$context` parameter so a
  producer can personalize by `customer_id`. MFTF coverage (`AdminContentBlockRecommendationsOnSiteTest`)
  verified by hand against a real local Magento install first (real admin UI, real guest order, real
  anonymous storefront visit) before being written, after `{{widget}}` and the CMS page's own "Layout Update
  XML" field (the latter turned out to be a dead end - `Magento\Cms\Model\Page::beforeSave()` unconditionally
  wipes that field to null unless a custom layout file is already registered and selected) both failed.
- Product feed export to shopping channels — a real, standalone Google Merchant Center-compatible
  XML feed (`Model/ProductFeed/GoogleMerchantFeedGenerator.php`), distinct from the existing
  `product_feed` content block (a small curated HTML grid inside campaigns/on-site, not an
  exportable file). `Cron/RefreshProductFeed.php` regenerates a cached copy every 6 hours
  (`ordo_product_feed_cache`, same "generate on a schedule, serve the cache" split as the RSS
  content-block cache); `Controller/ProductFeed/Index.php` (public, unauthenticated) serves it at
  `/ordo/productfeed/index`; an admin "Refresh Now" link on the dashboard
  (`Controller/Adminhtml/ProductFeed/RefreshNow.php`) regenerates it synchronously. Config under
  "Shopping Feed" (enabled/title/description).
- Ad-audience sync (Google Ads / Meta) — new `ordo_ad_audience` admin CRUD entity (segment +
  platform + external audience id), `Cron\SyncAdAudiences` resolves a segment's real current
  members (`Model\Segment\SegmentMemberResolver`, the same resolver `in_segment`/segment bulk
  actions already use), hashes their emails to the shared SHA-256 spec both platforms require
  (`Model\AdAudience\PiiHasher`), and hands the list to the configured platform's
  `SyncClientInterface`: `GoogleAdsSyncClient` (OAuth refresh-token exchange +
  create/addOperations/run against the OfflineUserDataJobService REST endpoints) or
  `MetaSyncClient` (Custom Audience create + `usersreplace`). Plain HTTP via
  `Magento\Framework\HTTP\Client\Curl`, no new SDK dependency — same choice `RssFetcher` already
  made for its own external call.
- GDPR/consent manager — new `ordo_customer_consent` table (per-customer, per-channel: email/
  sms/push), `Model/ConsentManager.php` is the single source of truth `send_email`/`send_sms`
  both check before sending anything (opt-out register, not opt-in — a customer with no row is
  treated as consented, so this never retrofits existing customers into a breaking prior-opt-in
  requirement). New admin page (`admin/ordo/gdpr/index`, linked from the dashboard) to search a
  customer by email, toggle their per-channel consent, download a full data-subject export
  (`Controller/Adminhtml/Gdpr/Export.php`), and erase every row this module holds about them
  (`Controller/Adminhtml/Gdpr/Erase.php`).
- Single-question satisfaction/NPS survey action (`nps_survey`) — same queue-and-poll delivery
  shape as `popup`/`notify`: new `ordo_survey_prompt` table holds both the queued 0-10 question
  and its eventual response in one row, `Controller/Track/Survey.php` claims and hands it out
  (claim-before-use, same as `popup`), a real click posts to `Controller/Track/
  SubmitSurveyResponse.php` which records the answer once and never overwrites it. New
  `nps_score_at_least` segment/campaign condition (`Model/Campaign/Condition/
  NpsScoreAtLeast.php`) reads a customer's most recent answered score, reusing the same
  dedicated "threshold" field `score_at_least` already has — no new admin field needed for the
  condition side. `Cron/PruneSurveyPrompts.php` cleans up responded/expired/stale-delivered rows.
- Persistent in-site notification action (`notify`) — non-modal, sibling to the existing `popup` action, but
  never claimed-and-gone: new `ordo_notification` table, `Controller/Track/Notification.php` returns every
  unread row on every poll (unlike `Popup.php`'s one-shot claim), `Controller/Track/DismissNotification.php` is
  the only thing that marks one read, and `Cron/PruneNotifications.php` cleans up read/expired rows. Reuses
  `popup`'s own admin fields (headline/body/cta_label/cta_url) and `tracker.js`'s existing poll-loop pattern.
- Loyalty tiers on top of lead scoring — `Model/LoyaltyTierCalculator.php` maps the existing `ordo_customer_score`
  running total (the same score `score_at_least` already reads) into Bronze/Silver/Gold, configurable via two new
  `lead_scoring` config thresholds. New `loyalty_tier_at_least` campaign/segment condition (`{tier}`, no dedicated
  admin field yet — via the Params JSON fallback) and a new dashboard stat showing the customer count per tier.
- SendGrid-backed `send_email` delivery tracking — closes the gap this file's own ROADMAP.md previously
  flagged. Writes to the same channel-generic `ordo_message_log` `send_sms` already writes to: a per-send
  `Message-ID` header (`Model/Email/MessageIdGenerator.php`) is set via `Plugin/Email/
  EmailMessageMessageIdPlugin.php` on `Magento\Framework\Mail\EmailMessageInterfaceFactory::create()` — the
  only reachable interception point, since `TransportBuilder` itself exposes no public seam to reach the
  message it builds (no `getMessage()`, `prepareMessage()` is protected) — then `Controller/Email/
  StatusCallback.php` (public, unauthenticated, ECDSA-signature-verified via `Model/Email/
  SendGridSignatureValidator.php`, same trust model as `send_sms`'s own Twilio callback) correlates a later
  SendGrid Event Webhook delivery/bounce/dropped event back to that row. Scoped to the `send_email` campaign
  action only, not every `TransportBuilder` call site in this Magento install (see that class's own docblock).
  New "Email Delivery Tracking (SendGrid)" config section holds the webhook's verification key.

### Verification

- `VERIFICATION.md`'s manual checklist re-run end to end against PHP 8.4.25 / Magento Open Source
  2.4.9 (previous full pass was against 2.4.7/PHP 8.2 — see below) — install, static checks, admin UI
  (real browser via Playwright, not just HTTP status codes), campaign engine wiring, and real
  on-site tracking (`page_view` event through `tracker.js`, `POST /ordo/track/event`, DB row with
  `customer_id IS NULL`) all pass. Found and fixed along the way:
  - This module's own `vendor/` (dev tooling — phpunit/phpstan/codeception) was being copied into
    consumer installs via Composer's `path` repository (`options.symlink: false` copies the whole
    directory, not just the package), duplicate-declaring classes and crashing
    `setup:di:compile`. Fixed with `.gitattributes` `export-ignore` rules.
  - `phpstan.neon`'s `includes:` referenced `vendor/bitexpert/phpstan-magento/extension.neon`
    relative to itself — only ever worked because of the bug above. Switched to `%rootDir%`-relative
    so it resolves correctly wherever PHPStan itself is installed.
  - `VERIFICATION.md`'s static-checks step instructed installing PHPStan into the *consuming*
    Magento project — conflicts with Magento 2.4.9's own pinned dev tooling
    (`magento/magento-coding-standard` → `rector` → `phpstan/phpstan ^1.12`, incompatible with this
    module's `bitexpert/phpstan-magento ^0.43` → `phpstan/phpstan ^2.0`). Corrected to run from this
    module's own checkout instead, matching what CI (`.github/workflows/ci.yml`) already does.
  - `system.xml`'s comment on `tracking/enabled` was stale, claiming `tracker.js` "loads sitewide
    regardless of this setting" — `view/frontend/layout/default.xml` was since changed to gate the
    block on that setting (a real, deliberate improvement; the comment just never caught up).

### Fixed

- **Double-execution race in `Cron\RunScheduledCampaignActions`** — claiming a due row was a plain
  load()-then-save(), so two overlapping cron runs could both "win" the same row and both dispatch
  its action (email/SMS/coupon) twice. `Model\ResourceModel\Campaign\ScheduledAction::claim()` now
  does the claim as a single atomic conditional `UPDATE ... WHERE executed_at IS NULL`.
- **Same race in order approval** — `OrderApprovalManagement::approveByToken()`/`rejectByToken()`
  loaded then saved without a lock, so two concurrent requests for the same token (a double click,
  a forwarded email opened twice) could both pass the "still pending" check and one order could
  end up both approved and rejected. `Model\ResourceModel\OrderApproval::claimPending()` now
  atomically transitions `status` from `pending` via a conditional `UPDATE`, checked *before* the
  order is ever touched.
- **Double-counting in lead scoring** — `Observer\EvaluateCustomerScoreRules` read
  `getDemographicScore()`/`getScore()` then wrote `addPoints()`/`setDemographicScore()` as four
  separate, unlocked calls, so two overlapping `customer_save_after` events could both read the
  same stale old value and each apply the same delta, inflating the total by 2x. New
  `CustomerScoreManager::applyDemographicScore()` does the whole read-modify-write atomically
  inside one transaction (`SELECT ... FOR UPDATE` on both rows).
- **Resend-on-crash in 6 reminder/alert crons** — `SendWinBackEmails`, `SendOfferExpiryReminders`,
  `SendReorderReminders`, `SendCreditLimitAlerts`, `SendAbandonedCartReminders`,
  `EscalateStalePendingApprovals` all wrote their "already sent" record *after* the send call, so a
  crash in between caused a duplicate send on the next cron tick. All six now claim (write the
  dedupe record) *before* sending, and roll the claim back if the send itself then genuinely
  fails, so a real failure is still retried next run without risking a duplicate on a crash.
- **Ad-audience sync bypassed consent entirely** — `Cron\SyncAdAudiences` uploaded every matching
  segment member's hashed email to the configured ad platform with no consent check anywhere in
  the path. New `ConsentManager::CHANNEL_ADS` (now `ConsentChannel::Ads`), checked per customer
  before hashing/upload.
- **Win-back email bypassed consent entirely** — `Cron\SendWinBackEmails` had no `ConsentManager`
  check at all; a customer who opted out of email still received it. Added the same consent gate
  `send_email`/`send_sms`/`send_whatsapp` already apply, and extended it to
  `SendOfferExpiryReminders`/`SendReorderReminders`/`SendCreditLimitAlerts`/
  `SendAbandonedCartReminders` for consistency.
- **RFM scored a zero-order customer as "555" (the best possible score) on a degenerate dataset**
  (a brand-new/empty store, or any customer base where every customer's metrics happen to be
  identical) — the count-based percentile formula counted such a customer as "≤/≥ itself" and
  landed them at percentile 100 on all three axes, the opposite of "a zero-order customer is never
  a top spender." `RfmCalculator::computePercentileRanks()` now scores a zero-order customer at
  exactly percentile 0 on all three axes directly, bypassing the formula for that customer while
  still counting them as a data point for everyone else's percentile.
- **Google Ads/Meta ad-audience sync silently accepted partial API failures** — both
  `GoogleAdsSyncClient` (`partialFailureError` in an HTTP 200 `addOperations` response) and
  `MetaSyncClient` (`num_invalid_entries` in an HTTP 200 `usersreplace` response) previously never
  inspected these fields, so `Cron\SyncAdAudiences` recorded a full sync success even when the
  platform rejected some or all of the batch.
- **`Controller\Adminhtml\Gdpr\SetConsent`'s channel allow-list had quietly gone stale** — a
  hand-maintained array of valid channel strings was missing `whatsapp` entirely (added when that
  channel shipped, this list wasn't updated), silently blocking admins from ever opting a customer
  out of WhatsApp from this screen. `ConsentManager`'s channels are now a backed enum
  (`Ordo\Automation\Model\ConsentChannel`) instead of string constants, and `SetConsent` validates
  via `ConsentChannel::tryFrom()` against that one source of truth instead of keeping a second,
  independently-maintained list that can go stale the same way again.
- Plaintext phone number logged on an E.164-validation failure in `Model\Campaign\Action\
  SendWhatsApp` — inconsistent with the rest of the module's PII handling (see
  `Model\AdAudience\PiiHasher`); the customer id alone is enough to look the record up.
- Missing indexes found via a code audit: `ordo_ad_audience.enabled` (scanned every
  `Cron\SyncAdAudiences` run), `ordo_free_gift_offer.enabled` (checkout hot path),
  `ordo_whatsapp_template.status` (scanned every campaign flow editor load), and a composite
  `ordo_order_approval(status, created_at)` (`Cron\EscalateStalePendingApprovals`' own stale-filter
  query).

All of the above found via a dedicated correctness/security/data-integrity code-audit pass (three
parallel subagent reviews); every fix above ships with new regression test coverage reproducing
the original bug.

- Stored XSS in the campaign flow editor — `Block/Adminhtml/Campaign/Edit/Flow.php`'s
  `getFieldsConfigJson()`/`getFlowDataJson()` are embedded raw (`@noEscape`) directly inside a
  `<script>` block, not an HTML attribute `escapeHtmlAttr()` would cover. A literal `</script>`
  in any admin-authored text reaching that JSON (action/condition params, content block names)
  would close the script tag early. Fixed with `JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|
  JSON_HEX_QUOT` on both `json_encode()` calls. Found via a dedicated security-audit subagent pass.
- `Cron\SendCreditLimitAlerts` re-loaded every customer via EAV a second time inside its own loop
  (`CreditLimitCalculator::getCreditLimit()`/`getUsedCredit()`), on top of the batch load
  `CustomerMapBuilder` already did — real impact at a few thousand credit-limit customers. New
  `CreditLimitCalculator::getCreditLimitFromCustomer()` (works off an already-loaded customer)
  and `getUsedCreditForCustomers()` (one `GROUP BY` query for every customer instead of one query
  per customer) close this. `Cron\SyncAdAudiences` had the same shape for resolving segment
  members' emails — switched to the existing `CustomerMapBuilder`. Found via a dedicated
  performance-audit subagent pass.
- `SendSalesRepDigest`'s email always rendered an empty customer list — Magento's `{{for}}` directive silently
  skips non-array loop items; `customer_names` was a plain `string[]`. Fixed by using `array{name: string}[]`.
- `setup:install`/`setup:upgrade` crashed on this module's data patches — `AbstractCustomerAttributePatch`
  lived alongside its concrete subclasses in `Setup/Patch/Data/`, and Magento's `PatchReader` globs every file
  there as a patch class with no abstract check. Moved to `Setup/Patch/AbstractCustomerAttributePatch.php`.
- Campaigns grid still showed the deprecated single `trigger_event` column (empty since the multi-trigger
  migration) — now joins `ordo_campaign_trigger` and shows every trigger, comma-separated.

### Changed

- `send_sms` (`TwilioSmsSender`) now authenticates outbound Twilio API calls with a Restricted API Key
  (new `Twilio API Key SID`/`Twilio API Key Secret` config fields) instead of the Account Auth Token, per
  Twilio's own recommendation (<https://www.twilio.com/docs/iam/api-keys>) — limits the blast radius of a
  leaked credential to Programmable Messaging instead of full account access. The Auth Token itself stays in
  config: `Controller\Sms\StatusCallback`'s webhook signature check always requires it (Twilio signs
  `X-Twilio-Signature` with the Auth Token regardless of how outbound calls are authenticated), so it
  couldn't be retired. Verified against a real Twilio trial account end to end, both directly
  (`TwilioSmsSender::send()` against the live API, not just the unit tests' faked HTTP transport — message
  delivered, status `delivered` per the Twilio API) and through the full campaign action
  (`Model\Campaign\Action\SendSms::execute()` against a real customer/`ordo_sms_phone`/`ConsentManager`,
  writing a real `ordo_message_log` row with `status=sent` and the live provider message id), and the
  `Controller\Sms\StatusCallback` webhook (tunneled the local Docker setup's port through ngrok, pointed
  `web/secure|unsecure/base_url` at the public URL so `CallbackUrlBuilder` produces a real reachable
  callback, and confirmed Twilio's own genuine signed POST updated the `ordo_message_log` row from `sent` to
  `delivered` — a real DB round trip driven by a real X-Twilio-Signature, not a computed-in-test one).

### Fixed

- **Every `type="obscure"` config field in `Helper\Config` was returning ciphertext, not the decrypted
  secret, when read at runtime.** `Magento\Config\Model\Config\Backend\Encrypted` only decrypts when its
  own `Value` object is loaded (the admin config edit form) — a plain `ScopeConfigInterface::getValue()`
  call, which is what every getter in this class used, returns the raw encrypted string. Affected all 10
  obscure fields: Twilio Auth Token, Twilio API Key Secret, the 3 Google Ads OAuth secrets, the Meta access
  token, the SendGrid webhook verification key, and the 3 WhatsApp (Meta) secrets. In production this meant
  every outbound API call using one of these credentials would have authenticated with ciphertext (Google
  Ads/Meta/Twilio would reject it, as reproduced live via `TwilioSmsSender` before this fix — HTTP 401), and
  every inbound webhook signature check (SMS, WhatsApp, SendGrid) would have compared against ciphertext,
  silently rejecting every genuine callback. Fixed by routing every obscure-field getter through a new
  `Config::decryptedConfig()` helper that explicitly calls `EncryptorInterface::decrypt()`. Found while
  live-testing the Twilio API Key change above — never caught by the existing unit tests because they mock
  `Config` directly with already-decrypted fixture values, never exercising the real encrypt/decrypt round
  trip.
- Deduplicated the `*PercentileAtLeast` campaign conditions and the customer-attribute Setup patches into shared
  base classes (`AbstractPercentileAtLeast`, `AbstractCustomerAttributePatch`) — no behavior change.
- Extracted `Model/Cron/CronRunLogger.php` for the shared per-item-failure/run-summary log shape, adopted across
  all 15 crons that had it duplicated inline.
- Extracted `Model/Campaign/Action/ContextTargetResolver.php` (+ `ContextTarget` value object) for the
  byte-for-byte-identical customer_id-or-visitor_id resolution block duplicated across `ShowPopup`, `Notify`,
  and `NpsSurvey` — no behavior change. Found via a design-review subagent pass.

### Fixed

- Root-caused a run of intermittent MFTF failures on the `segment`/`tracking` matrix legs down to a real,
  reproducible bug in three test files, not flakiness: `in_segment`, `loyalty_tier_at_least`, and
  `nps_score_at_least` all have dedicated field descriptors in `Flow.php`'s `getFieldsConfig()` (rendered as
  their own `<select>`/`<input>` by `campaign-flow-editor.js`), but the affected tests' own comments claimed
  otherwise and set a nonexistent `data-field="params_json"`, which jQuery silently no-ops on — the real field
  was left at its default, never the value the test intended. `AdminEditSegmentConditionChangesMembershipTest`'s
  `in_segment` condition pointed at the wrong (or no) segment on every order regardless of the segment-threshold
  edit the test exists to prove matters; `AdminCampaignNpsSurveyActionTest`'s `nps_score_at_least` condition
  saved with `params={}` (no threshold at all). No production code was wrong — `SegmentMatcher` and
  `NpsScoreAtLeast` both behaved correctly given the malformed condition rows the tests themselves created.
- Two smaller, genuine MFTF-only bugs found while chasing the above: a missing click to expand the segment
  edit page's collapsed-by-default "Bulk actions" `<details>` panel before waiting for its now-hidden select
  (`AdminCampaignNpsSurveyActionTest`), and a fixed 2-second wait after a survey answer's fire-and-forget POST
  that wasn't reliably enough time under CI load — replaced with a real poll
  (`VisitorEventHelper::waitForSurveyResponseRecordedByEmail()`).

<!-- markdownlint-enable MD024 -->

## [0.9.5]

First full pass verified end to end against a real Magento Open Source 2.4.7 instance, including a real order
placed through storefront checkout, held for approval, approved via the token link, and released.

### Added

- Multi-trigger campaigns — trigger event moved from a single `ordo_campaign.trigger_event` column to its own
  child entity, `ordo_campaign_trigger` (`CampaignTriggerInterface`); REST: `/V1/ordo/campaign-triggers`.
- Editable Drawflow scenario canvas on the campaign edit page — visual trigger(s) → conditions → actions graph,
  drag-and-drop palette, dedicated fields per condition/action type instead of a raw JSON textarea.
- Product recommendations (`add_product_recommendations` campaign action) — co-purchase affinity via SQL against
  order history, falling back to store-wide best-sellers.
- Lead scoring — demographic-attribute scoring rules (`ordo_score_rule`), applied on `customer_save_after`, with
  a `score_threshold_crossed` campaign trigger.
- Popup targeting — frequency capping and an `element_clicked` tracked event type.
- Dynamic content blocks (`ordo_content_block`: snippet/RSS/product-feed), resolved by a new
  `add_dynamic_content` campaign action.
- Segments — bulk actions on current members (add tag/points), a standalone RFM report, percentile-based RFM
  conditions, and `Cron\RecomputeRfmScores` precomputing quintiles nightly.
- Full i18n coverage — `en_US`/`pl_PL` rebuilt to the module's full string surface; 10 machine-translated locales
  added (`de_DE`, `fr_FR`, `es_ES`, `it_IT`, `pt_BR`, `zh_Hans_CN`, `ja_JP`, `ru_RU`, `uk_UA`, `nl_NL`).
- SMS campaign action (Twilio) — `send_sms`, delivery tracked via `ordo_message_log` and a signature-verified
  status webhook; opted-out recipients recorded distinctly from a generic failure.

### Fixed

- `HoldOrderForApproval` recorded `order_id = 0` on every `ordo_order_approval` row — read
  `$order->getEntityId()` before the order's own save assigned it. Fixed by reordering the two saves.

## [0.9.4]

### Fixed

- Audited and fixed all 12 instances of a `?: $default` config-getter bug in `Helper/Config.php` that treated an
  explicit `0` as unset. Extracted a single `intConfig()` helper.

## [0.9.3]

### Fixed

- `VisitorEventLogger::attributeVisitorToCustomer()` never re-ran aggregation after backfilling a visitor's
  events on login — a threshold crossed pre-login stayed untagged until the next scheduled run.
- `Config::getTrackingRetentionDays()` treated `0` ("prune everything") as unset, falling back to the 7-day
  default.

## [0.9.2]

### Fixed

- `etc/di.xml` wired `CheapestItemFree` against the wrong extension point (`Validator::calculators` doesn't
  exist in Magento 2.4.x; the real one is `CalculatorFactory::discountRules`).
- `QualifyingSetTracker` gave every item in the cart 100% off, not just the cheapest — `Quote\Address\Item::
  getItemId()` is null during real discount collection, and the null cast to `0` made every item match. Switched
  identity from item id to SKU.

## [0.9.1]

### Fixed

- Every custom customer attribute this module defines (`ordo_credit_limit`, `ordo_order_spend_limit`,
  `ordo_approval_admin_email`, the 3 `ordo_sales_rep_*` fields) silently failed to persist — the setup patches
  set `user_defined => true` without `group`, so `EavSetup::addAttribute()` never attached them to an attribute
  set, and `AbstractEntity::_collectSaveData()` silently drops values for attributes outside the entity's set.
  Fixed by adding `'group' => 'General'` to all 6 attribute definitions.

## [0.9.0]

### Added

- Dedicated fields per condition/action type (`tag`, `amount`, `rule_id`, `prefix`, `template`, `message`) in
  `ordo_campaign_form.xml`, shown/hidden via `<switcherConfig>`. `params_json` remains as fallback.

### Fixed

- `<switcherConfig>` was on the target fields instead of the controlling `type` select.
- `ordo_campaign_form.xml`'s `<dataSource>` was missing `<submitUrl path="ordo/campaign/save"/>`.
- `Save.php` read `$data['conditions']`/`$data['actions']` directly, but the dynamicRows posted structure is
  double-nested (`conditions[conditions][0][...]`) — conditions/actions never actually persisted before this fix.

## [0.8.5]

### Added

- Custom admin dashboard (`ordo/dashboard/index`) — server-rendered, not a UI Component.

### Changed

- Admin menu is now a single flat entry pointing at the dashboard, with Campaigns/Reorder Cycles/Configuration
  linked as cards from it.

## [0.8.4]

### Fixed

- Several admin controllers didn't implement `HttpGetActionInterface`/`HttpPostActionInterface` — Magento's
  `BackendValidator` silently rejected the requests before `execute()` ran.
- `ordo_campaign_form.xml`'s knockout template resolved to `templates/form/default.xhtml`, which binds to an
  `areas` scope nothing in this form ever creates — permanent silent hang. Fixed via
  `templates/form/collapsible`.

## [0.8.3]

First run against a live Magento Open Source 2.4.7 instance. 12 bugs found and fixed.

### Fixed

- `Api/CampaignRepositoryInterface.php`, `Api/OfferRepositoryInterface.php` — incomplete `@return` docblocks
  broke the WebAPI reflection generator.
- `Model/Campaign.php`, `Model/Offer.php` — `setEntityId()` was parameter-incompatible with `AbstractModel`.
- `Model/CampaignRepository.php`, `Model/OfferRepository.php` — `getList()` missing its declared return type.
- Three toolbar button blocks implemented a nonexistent Magento interface.
- `etc/acl.xml` — missing `Magento_Backend::stores_settings` ancestor created a conflicting ACL resource.
- Grid collections needed `mainTable`/`resourceModel` via `di.xml`, not `_init()`.
- `ordo_campaign_form.xml`'s `save` button referenced a nonexistent core class.
- `Model/Campaign/DataProvider.php` — undeclared dynamic property.
- `QualifyingSetTracker.php` called `$rule->getRuleId()`, which doesn't exist (only `getId()`).
- `Model/SalesRepEmailContext.php` called `->getFrontendName()` on a `StoreInterface`-typed value (only on the
  concrete `Store` model) — switched to `getName()`.
- `phpstan.neon` was missing `includes:`/using the wrong parameter key — PHPStan never actually ran.

## [0.8.2]

### Added

- `VERIFICATION.md` — install/test checklist for a fresh Magento Open Source instance.

## [0.8.1]

### Added

- `HasTagTest`, `AddTagTest` unit tests.
- First MFTF test, `AdminCreateCampaignTest.xml`.

## [0.8.0]

### Added

- On-site behavior tracking core — `tracker.js` (visitor cookie, `page_view`/`product_view`/`category_view`),
  `POST /ordo/track/event`, `customer_login` identity stitching, `VisitorAggregator`.
- `ordo_visitor_event` table with `PruneVisitorEvents` retention cron (default 7 days).

## [0.7.0]

### Added

- Campaign builder admin UI — grid and edit form with dynamicRows conditions/actions.
- Read-only "Reorder Cycles" admin grid.

## [0.6.0]

### Added

- `cart_abandoned` campaign event, dispatched from `SendAbandonedCartReminders`.
- `CheapestItemFree` custom SalesRule discount calculator (+ `QualifyingSetTracker`).

## [0.5.0]

### Added

- Campaign engine (`ordo_campaign`/`_condition`/`_action`, `CampaignDispatcher`, `ConditionPool`/`ActionPool`
  plug-in registry). Ships with `tag`/`order_total_gte` conditions and `add_tag`/`send_email`/`generate_coupon`
  actions. Triggers: `order_placed`, `customer_registered`, `tag_added`.
- `CouponGenerator` — mints single-use SalesRule coupon codes.
- REST service contract for campaigns (`/V1/ordo/campaigns`).

## [0.4.0]

### Added

- Sales-rep signature on automated emails, falling back to the store name when unassigned.
- Weekly sales-rep digest email grouping inactive customers by rep.
- Quality standards adopted: PHPStan `level: max`, unit tests per non-trivial class, planned MFTF/API coverage.
- Localization scaffold — `i18n/en_US.csv`, `i18n/pl_PL.csv`.

### Fixed

- Two email templates used an invalid `{{depend}}{{else}}` construct — replaced with independent `{{depend}}`
  blocks.

## [0.3.0]

### Added

- Order approval workflow — per-customer spend limit, `Pending Approval` order status, token-based
  approve/reject email.
- Escalation cron for stale pending approvals (capped at 3 resends).

## [0.2.0]

### Added

- B2C lifecycle automation — welcome email, nightly inactivity tagging, self-clearing win-back email.
- `CustomerTagManager` — shared add/remove/check/list-by-tag service.

## [0.1.1]

### Added

- Proactive credit limit alerts — cron warning at a configurable threshold (default 80%).

## [0.1.0]

### Added

- First-party B2B offer/quote entity (`ordo_offer`) with a proactive expiry reminder.

## [0.0.1] — initial release

### Added

- Reorder reminders — recurring purchase pattern detection per customer/SKU.
- Abandoned cart recovery — inactive carts above a configurable subtotal, capped per cart.
- Module skeleton.
