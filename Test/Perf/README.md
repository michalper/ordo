# Large-store seed dataset

One shared dataset for the before/after numbers AGENTS.md "Performance rules" → "Prove it" asks
for, so every PR measures on the same data instead of its own ad-hoc seed. Plain SQL plus a small
shell wrapper, all set-based (`INSERT ... SELECT` from a numbers table). The data is deterministic:
the same `SCALE` gives the same rows every time.

This folder is dev tooling only. It is `export-ignore`d (see `.gitattributes`), so it is not in the
release archive and is not copied into a Magento install's `vendor/`. Run it from the repo checkout.

## Running it

From the repo root, with the `magento-ordo-test/` sandbox running next to the checkout:

```bash
Test/Perf/perf-seed.sh counts > /tmp/before.txt   # optional: snapshot to diff against later
Test/Perf/perf-seed.sh seed                       # full size, 3-4 minutes
SCALE=0.1 Test/Perf/perf-seed.sh seed             # a tenth of everything, for quick runs
Test/Perf/perf-seed.sh cleanup                    # remove it again, about 8 minutes
Test/Perf/perf-seed.sh counts | diff /tmp/before.txt -   # no output = cleanup was exact
```

- `SANDBOX=/path/to/magento-ordo-test` if the sandbox is not next to the checkout.
- `MYSQL_CMD="mysql -h127.0.0.1 -P43306 -uroot -proot magento"` to use another client instead of
  `docker compose exec db mysql`.
- `seed` refuses to run while seeded data (or the leftovers of a failed seed) is present - run
  `cleanup` first. `cleanup` also works after a failed seed.

**Stop the sandbox cron while the data is in place** unless you are measuring a cron, otherwise
every Ordo cron starts working through 50k customers and 60k carts on its own schedule (and sends
emails to the seeded addresses, which only reach MailHog):

```bash
docker compose exec php supervisorctl stop cron      # in magento-ordo-test/
docker compose exec php supervisorctl start cron     # after cleanup
```

Both commands raise MySQL's `innodb_buffer_pool_size` and `innodb_redo_log_capacity` to 1 GB
while they run and put the original values back when they exit (with the sandbox's 128 MB / 100 MB
defaults a full cleanup took 16 minutes). `PERF_TUNE=0` skips that.

Measured in the sandbox: full size `seed` 3-4 minutes (172-252 s), `cleanup` about 8 minutes
(deleting half a million orders from tables with a dozen indexes each is the slow part); `SCALE=0.01`
a few seconds each.

## What it creates (SCALE=1)

| Data | Rows | Shape |
| --- | --- | --- |
| Customers (+ default address, admin grid row) | 50,000 | 70% have ordered; 2% B2B (Wholesale group); every 7th Retailer group; every 20th on the second website; billing country mostly PL/DE/US |
| Categories | 200 | 20 top-level under the default root, 9 children each |
| Products (simple) | 20,000 | name, price, weight, status (every 50th disabled), visibility, tax class, stock (every 25th out of stock), one leaf category + its parent, website 1 (every 4th also website 2) |
| Orders (+ item, billing address, payment, admin grid row) | 500,000 orders, ~1.5M items | last 3 years, more recent more frequent; 10% guests; most orders on a small set of heavy (B2B) accounts, the rest spread so there are plenty of one- and two-order customers; 8% canceled, 3% closed (refunded), 4% processing, 2% pending, rest complete; 1-5 lines per order, popular SKUs favoured |
| Quotes (+ items) | 60,000 carts, ~150k items | 25k customer carts (distinct customers), the rest guests (a third without an email); 75% active; last touched within 180 days, about 1 in 8 within the last 24 hours |
| Visitor events | 1,000,000 | the last 7 days (the default raw-event retention), ~200k visitors, a quarter stitched to a customer; page/product/category views, cart adds, checkout starts, clicks, no-result searches |
| Campaigns | 5 | disabled, so they never fire; only there for message log rows to point at |
| Message log (+ opened/clicked events) | 300,000 (+ ~130k) | last 12 months, email and SMS, delivered/sent/failed/opted out/suppressed |
| Customer tags | ~35,000 | vip, wholesale_buyer (B2B), newsletter, win_back_candidate, loyal |
| Segments | 5 | tag, order count, total spent, category purchase, nested group (country + recency) |

Not created: URL rewrites (products open by id, not by URL key), product images, configurable or
bundle products, invoices/shipments/credit memos, order status history, quote addresses/payments,
price/search indexes. If a measurement needs the storefront catalog or search, run
`bin/magento indexer:reindex` after seeding and again after cleanup (index tables are not part of
the cleanup check).

## How rows are recognised

| Data | Marker |
| --- | --- |
| Customers | email `perf-<n>@perf.seed` |
| Guest orders and carts | email `perf-guest-...@perf.seed` |
| Products | SKU `PERF-<n>` |
| Categories | name `PERF Category <n>` |
| Orders | order number `PERF-<n>` |
| Quotes | `customer_note = 'PERF-SEED'` |
| Visitor events | `visitor_id` `perf-v<n>` |
| Message log | `provider_message_id` `PERF-<n>` |
| Segments, campaigns | name `PERF ...` |

`seed` first saves the AUTO_INCREMENT of every table it writes to, of every `ordo_*` table and of
Magento's indexer changelog tables (`*_cl`, which Magento's own triggers fill for every inserted
customer/product) in a `perf_seed_state` table. `cleanup` deletes by the markers above, plus any `ordo_*` row (score,
reminder log, tag, message, ...) that a cron or measurement wrote for a seeded customer, order,
cart or product while the data was there - but only rows inserted after the seed, so leftover
sandbox rows that happen to point at a reused id stay. It removes the changelog rows the seed and the
cleanup produced (unless the indexer cron already consumed some - another reason to keep cron
stopped), puts every AUTO_INCREMENT back and drops `perf_seed_state`. Pre-existing data is not touched; `counts` before seeding and after
cleanup are identical (row count and AUTO_INCREMENT per table).

## How to measure

Measure the same thing before and after the change, on the seeded data, and put the numbers in the
PR.

**Config cache.** The sandbox runs with the `config` cache disabled, which adds about 240 queries
of config loading to every request (and every bootstrap) and hides what the change does. Enable it for the
measurement and disable it again afterwards (do not leave the sandbox changed):

```bash
docker compose exec php bin/magento cache:enable config
# ... measure ...
docker compose exec php bin/magento cache:disable config
```

**EXPLAIN** every new or changed query on the seeded data and check it uses the index you expect
(`key`, `rows`, no `Using filesort` / `Using temporary` on a big table):

```bash
docker compose exec -T -e MYSQL_PWD=root db mysql -uroot magento \
  -e "EXPLAIN SELECT ... FROM sales_order WHERE customer_id = 123 AND state = 'complete'"
```

**Time, peak memory and query count of a cron or service** - a throwaway bootstrap script fed
through stdin, so no file is left in `magento/var` or anywhere else:

```bash
docker compose exec -T php php -d memory_limit=-1 <<'PHP'
<?php
require '/var/www/magento/app/bootstrap.php';
$bootstrap = \Magento\Framework\App\Bootstrap::create(BP, $_SERVER);
$om = $bootstrap->getObjectManager();
$om->get(\Magento\Framework\App\State::class)->setAreaCode('crontab');
$profiler = $om->get(\Magento\Framework\App\ResourceConnection::class)->getConnection()->getProfiler();
$profiler->setEnabled(true);
$start = microtime(true);
$om->get(\Ordo\Automation\Cron\RecomputeRfmScores::class)->execute();
printf("%.2f s, peak %.1f MB, %d queries\n", microtime(true) - $start,
    memory_get_peak_usage(true) / 1048576, $profiler->getTotalNumQueries());
PHP
```

**Queries per HTTP request** (admin page, storefront page, AJAX endpoint) - the MySQL general log,
switched on only around the request. The sandbox's `log_output` is `TABLE`, so it lands in
`mysql.general_log`; count only the rows written since the request started:

```bash
start=$(docker compose exec -T -e MYSQL_PWD=root db mysql -uroot -N -e "SELECT NOW(6); SET GLOBAL general_log = 1")
curl -s -o /dev/null -w '%{time_total}s\n' 'http://localhost:48080/customer/section/load/?sections=cart'
docker compose exec -T -e MYSQL_PWD=root db mysql -uroot -N -e "SET GLOBAL general_log = 0;
  SELECT COUNT(*) FROM mysql.general_log WHERE event_time >= '$start' AND user_host LIKE 'magento%'
  AND command_type IN ('Query', 'Execute')"
```

For that request the sandbox gives 249 queries with the config cache disabled and 12 with it
enabled - which is why the config cache has to be on for the measurement.
