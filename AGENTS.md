# AGENTS.md

Magento 2 module `michalper/ordo` (marketing automation for Ordo/Sellina): a campaign-scenario builder (triggers → conditions → actions) with a Drawflow-based flow editor.

## Directory structure (contract)

- `docs/CHANGELOG.md` — history of decisions and changes (moved here from `CHANGELOG.md` at the root).
  Released sections only: a PR adds its entry as a `changelog.d/<section>/<name>.md` fragment
  (see `changelog.d/README.md`), assembled into a dated section at release time.
- `docs/adr/` — Architecture Decision Records; decisions you can't reconstruct from the code alone.

### When to write an ADR

Add a new `docs/adr/NNNN-short-title.md` (next free number, same Status / Context / Decision /
Consequences layout as the existing ones) in the same PR whenever a change:

- picks one approach over a real alternative (e.g. DB vs. cache, cron vs. observer, queue vs. sync),
- deliberately deviates from a pattern this codebase normally uses (e.g. "not a unique constraint"),
- accepts a known limitation or trade-off that a future contributor could mistake for a bug.

Write down *why*, including the alternatives rejected. If the only rationale is "it seemed simpler",
say that. Don't write an ADR for bug fixes, refactors, or features that follow an existing pattern
unchanged — `docs/CHANGELOG.md` covers those. An ADR is never edited to reflect a later change of
mind: add a new ADR and set the old one's Status to "Superseded by ADR NNNN".

- `.env.example` — environment variable contract (today: `Test/Api/*` only, see `Test/Api/README.md`).
- `README.md` / `README.pl.md` — functional description of the module (EN/PL), don't duplicate that content here.
- `ROADMAP.md`, `VERIFICATION.md`, `API.md` — respectively: what's in progress, what's been manually/test-verified, REST API reference.

## How to test changes

This directory is a standalone module repo — there's no `vendor/` here, so tests can't be run directly from it. Unit tests run in a separate Magento environment:

- Test environment: `/Users/michalper/Projects/magento-ordo-test/`
  - `docker-compose.yml` — services `db` (MySQL 8), `opensearch`, `php` (container `ordo_test_php` by default), `selenium`.
  - `magento/` — a full Magento Open Source 2.4.9 install.
  - This directory (`mma`) is mounted into the php container as `/var/www/mma`, from a host path
    set by `ORDO_SOURCE_PATH` in that directory's own `.env` (defaults to this repo's own checkout).

**Only one branch/worktree can be live-tested per instance at a time** — the `php` container's
`/var/www/mma` mount reflects whatever's actually checked out at `ORDO_SOURCE_PATH` on the host, so
two agents/processes must not run `Test/Integration`/MFTF against the *same* instance concurrently
(composer refreshes and queue-consumer stop/start would race). Everything in `docker-compose.yml`
(container names, host ports, the mount path) is parametrized via `.env` specifically so a second,
independent instance can run in parallel against a second worktree instead — see that directory's
own `README.md`, "Running a second, parallel instance".

**Important pitfall:** the module is wired into Magento via a composer path repository with `"options": {"symlink": false}` — meaning Composer **copies** files into `vendor/michalper/ordo` instead of symlinking. **Changes to files in this repo aren't visible in the test environment until you refresh the copy via `composer update`.**

The module's `composer.json` no longer pins a `"version"` (versioning is via git tags only, per the maintainer's own instruction) — a path repository without a fixed version derives one from git automatically, so `composer update michalper/ordo` picks up file changes reliably. If tests still somehow see stale code after `composer update`, force a reinstall:

```bash
docker compose exec php sh -c "rm -rf vendor/michalper/ordo && composer update michalper/ordo"
```

### Commands

```bash
cd /Users/michalper/Projects/magento-ordo-test

# start the environment (if containers aren't running)
docker compose up -d

# after EVERY change to files in mma — refresh the copy in vendor/
docker compose exec php composer update michalper/ordo

# run this module's unit tests
docker compose exec php vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist vendor/michalper/ordo/Test/Unit

# or the whole Magento unit test suite (the module is included in it automatically)
docker compose exec php vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist
```

The module's tests are part of the standard `Magento_Unit_Tests_Other` test suite defined in `magento/dev/tests/unit/phpunit.xml.dist` (covers `vendor/*/module-*/Test/Unit`) — no extra configuration needed, just an up-to-date copy in `vendor/`.

## Coding standard — fix it locally, not in CI

CI (`ci.yml`, job `coding-standard`) runs two separate tools, both **report-only**, neither auto-fixes:

- `vendor/bin/phpcs` (Magento2 coding standard) — some of its violations are auto-fixable via `phpcbf`, but CI doesn't call it.
- `composer cs-check` (`php-cs-fixer fix --dry-run --diff`) — formatting, `use` ordering, etc.

Both have failed CI after a push (e.g. `$block->escapeHtml` instead of `$escaper->escapeHtml` in a new `.phtml`, import ordering in a new file) — even though both are fully auto-fixable. To stop that from recurring:

**Enable the git hook once per clone:**

```bash
git config core.hooksPath .githooks
```

`.githooks/pre-commit` runs `phpcbf` + `php-cs-fixer fix` on staged `.php` files and re-stages whatever it fixes — no need to remember it on every commit.

**Or manually before pushing:**

```bash
composer cs-fix    # phpcbf + php-cs-fixer fix, fixes in place
composer cs-check  # same thing CI runs — zero output = clean
vendor/bin/phpcs   # separate check, because phpcbf doesn't fix 100% of its own violations
```

## `db_schema.xml` table comments — no apostrophes, ever

Magento's declarative schema installer emits every `<table comment="...">` inside a
single-quoted `COMMENT='...'` clause without escaping it. An apostrophe in a table-level comment
(`"a customer's..."`, `"...it's left in place..."`, or even a stray quotation mark used as `'...'`)
breaks the generated SQL with a syntax error — but **only** the first time that specific table's
`ALTER TABLE`/`CREATE TABLE` actually runs against a real database, which for a table that already
exists (an `ALTER` adding/changing a column) can be long after the comment was originally written
and merged, since a fresh CI install's `CREATE TABLE` may quote it differently than an incremental
`ALTER TABLE ... COMMENT='...'` against a pre-existing table does. CI's single fresh install per
run does not reliably catch this. Column-level comments (`<column comment="...">`) are unaffected
— they're double-quoted in the generated SQL. Before adding or editing a `<table comment="...">`,
grep it for `'` and reword around it (drop the apostrophe, don't try to escape it).

## PRs auto-merge once CI is green

`main` has branch protection with required status checks: `unit-tests`, `static-analysis`, `rector`, `coding-standard`, `php-coverage`, `js-coverage`, `sonar`, `mutation-testing` (80% on a PR's changed lines alone - ADR 0101; the whole module, gated at `minMsi`/`minCoveredMsi` 69 in `infection.json5`, runs only on `main` after a merge - ADR 0127 - and not when only Markdown changed since the last green run there - ADR 0174), `codecov/patch`, `codecov/project`, `api-tests`, `integration-tests`. Repo settings have `allow_auto_merge` and `delete_branch_on_merge` both on.

This list was already caught drifting from the live API once (see git history of this paragraph) — re-verify it against `gh api repos/{owner}/{repo}/branches/main/protection` occasionally rather than trusting this paragraph on faith.

So opening a PR is not the end of the job — enable auto-merge on it right away, don't wait to be asked per PR:

```bash
gh pr create --fill
gh pr merge --auto --squash
```

Once the required checks go green, GitHub merges the PR (squash) and deletes the branch by itself — no manual follow-up step. A local `prc` shell function (`~/.zshrc`, not part of this repo) does both in one call for interactive use.

If a PR genuinely needs manual review/hold before merging, say so explicitly instead of enabling auto-merge on it.

A PR that only touches Markdown files (`**/*.md` — README/ROADMAP/docs/**/*.md) skips the expensive
PHP jobs entirely (`unit-tests-php`, `static-analysis`/`rector`/`coding-standard`'s own real `-run`
jobs, `mutation-testing-run`, `api-tests-magento`, `integration-tests-magento` all gate on a
`changes` job in each of `ci.yml`/`coverage.yml`/`api-tests.yml`/`integration-tests.yml`, via
`dorny/paths-filter`) - the required-check names themselves still report (via the same trivial-
aggregator trick the matrix jobs already use), just green-and-skipped instead of actually running,
so a docs-only PR auto-merges in well under a minute instead of waiting 20-30 minutes for
`mutation-testing`. `php-coverage`/`js-coverage`/`sonar` (and by extension `codecov/patch`/
`codecov/project`, posted by the Codecov App itself) deliberately always run regardless - skipping
their upload risks leaving those two checks stuck pending forever.

## New code needs its own tests — 100% unit coverage + a real system-level test

Every new feature (a new condition/action/trigger type, cron, controller, API endpoint, admin
page, etc.) ships with both of these, not just one:

1. **Unit tests covering 100% of the new/changed lines.** Enforced, not just hoped for:
   `codecov/patch` is a required status check on `main` (`codecov.yml`'s `coverage.status.patch`,
   `target: 100%`, `informational: false`) — it fails the PR if any new/changed line in the diff
   isn't exercised by a test, same way `unit-tests`/`static-analysis`/etc. already do. This is
   scoped to the *patch* (the diff), not the whole project — it doesn't retroactively fail a PR
   over a pre-existing gap in old code it didn't touch, and the project-wide coverage status
   (`coverage.status.project`) stays informational-only on purpose. If a PR's patch coverage check
   is red, add the missing test case before merging — don't lower the target, don't mark the line
   `@codeCoverageIgnore` to make it go away.

   Coverage only proves a line ran, not that a test would notice it breaking. So the
   `mutation-testing` check runs Infection on just the PR's changed lines and fails below
   80% MSI there (ADR 0101). The whole-module run (69%) is skipped on PRs and runs on `main`
   after each merge (ADR 0127). If it's red, the escaped mutants show up as annotations on the PR's
   own lines: add the assertion that kills them. Only a mutant that truly can't be killed (an
   `(int)` cast on a value that's already an int) gets a `// @infection-ignore-all` comment
   above its line - never lower the 80.
2. **A real, unmocked system-level test proving the feature actually works** — `Test/Integration/`
   or `Test/Mftf/`, whichever this codebase's own established criteria say is the right layer (see
   `CONTRIBUTING.md`'s "Making a change" section and `Test/Mftf/SCENARIOS.md`'s own legend): MFTF
   only when the behavior is genuinely browser/UI-observable (a new admin grid, a new form field
   that has to actually save and reload correctly); an Integration test otherwise (a new cron, a
   new condition/action type, a new REST/GraphQL endpoint, anything a `Test/Unit` mock could hide
   a real wiring bug behind). This repo's own `docs/adr/*`/`ROADMAP.md` history has many examples
   of "no MFTF needed here, nothing admin-visible beyond a generic dropdown already covered
   elsewhere, an Integration test is the correct and complete coverage" — that reasoning is still
   correct and this rule doesn't override it. What it does rule out is shipping a new feature with
   *only* `Test/Unit` mocks and no real-system proof at all — several merged PRs' own commit
   messages and ADRs document finding real wiring/integration bugs this way (a plugin never
   actually firing, a DI-registered class with the wrong virtual type, a save path silently
   dropping a field) that no amount of mocked-collaborator unit testing would have caught.

This applies going forward, to new work — it isn't a mandate to retrofit every pre-existing gap
`Test/Mftf/SCENARIOS.md` already tracks as an accepted, explained one.

## Performance rules — every change is judged against a big store

Ordo runs inside real Magento stores, not in a 15-order sandbox. Write and review every change as
if the store had **50k customers, 500k orders, ~1.5M order items, 20k SKUs and real storefront
traffic**. A full-repo audit in December 2026 found dozens of places that were fine on sandbox data
and would time out, run out of memory or stall other crons on a store that size. These rules exist
so that doesn't come back with the next feature. A PR that breaks one needs a written reason in its
description (and an ADR if it's a deliberate trade-off).

**HTTP requests (admin, storefront, REST, GraphQL, AJAX, observers on the request path)**

- No work whose cost grows with store data inside a request — not even behind a "single item"
  button. Resolving a segment, recalculating anything for all customers, regenerating a feed,
  deleting "all selected" rows, calling a slow external API in a loop: all of it goes to the Magento
  queue. The request only enqueues (deduplicated: a job already queued or running is not queued
  again) and returns at once; the UI shows "in progress" and polls a cheap status endpoint (one
  primary-key read, with backoff, stopping when done).
- Mass actions never iterate a full collection and save/delete row by row: delete/update by ids in
  chunks, or queue the job.
- Admin grids: no per-row queries in columns (batch-load for the ids on the current page), no
  aggregate over whole order history on every load (materialise it in a cron table or cache it),
  and the grid's COUNT query must not keep joins that don't change the row count.
- Storefront: nothing that disables the full-page cache for a page (`cacheable="false"` only on
  account/token pages), custom blocks declare cache identities so price/content changes purge
  them, and every AJAX call fired on page load is justified — count them per pageview in the PR.

**Crons and queue consumers**

- Never load an unbounded set into PHP: page by primary key / keyset (`id > last ORDER BY id
  LIMIT n`), never `fetchAll()` / `getList()` over a whole table, never full EAV models in a loop
  when only a few columns are needed (read those columns straight from the table).
- Every run has a cap (rows or a time budget) and finishes well inside its schedule interval; the
  claim columns let the next run continue where this one stopped. Retry loops stop after a run of
  failures from the same provider instead of hammering it.
- Long-lived consumers must not grow: no unbounded in-memory caches across messages, and nothing
  deferred to process shutdown.

**Database**

- Every new query's WHERE / JOIN / ORDER BY columns are covered by an index (leftmost prefix) —
  name the index in the PR. That includes queries on Magento core tables (see ADR 0112 for how this
  module adds an index to a core table).
- Every new table that is only ever appended to (logs, claims, events, history) gets a retention
  prune cron, and prunes delete in batches, not in one huge DELETE.
- Don't add an index that is a prefix of another index on the same table.

**Prove it**

- Measure before/after on seeded data of the size above (query count, peak memory, run time —
  `memory_get_peak_usage()`, the DB profiler, EXPLAIN) and put the numbers in the PR. "Works on the
  sandbox's 15 orders" is not a measurement.
- Seed that data with `Test/Perf/perf-seed.sh seed` (3-4 minutes, removed again exactly by
  `Test/Perf/perf-seed.sh cleanup`), not with your own ad-hoc SQL, so every PR measures on the
  same dataset. `Test/Perf/README.md` has what it covers and a measuring recipe (EXPLAIN, query
  count, peak memory, the config cache).

## Campaign dispatch is asynchronous (Magento queue)

Triggers (`order_placed`, `customer_registered`, `tag_added`) no longer call `CampaignDispatcher::dispatch()` directly from the observer — they publish a message on the `ordo.automation.campaign.dispatch` topic (`Model/Queue/CampaignDispatchPublisher.php`), consumed by `Model/Queue/CampaignDispatchConsumer.php`. This is so checkout/customer registration doesn't wait on condition/action evaluation.

This test environment **has no RabbitMQ** — Magento uses the default database-backed queue (DB queue driver). The consumer therefore has to actually run in the background, not just let messages pile up in the queue table.

**This is already automated in the test environment, nothing to do manually.** The `php` container (`Dockerfile.php` + `docker/entrypoint.sh` + `supervisord.conf` in `magento-ordo-test/`) starts via `supervisord` instead of `sleep infinity`:

- `entrypoint.sh` appends a `cron_consumers_runner` section with `cron_run => false` to `app/etc/env.php` on every container start (if `env.php` already exists, i.e. Magento is installed).
- `cron_run` is deliberately `false`, because the consumers are **not** run via cron — supervisord keeps them as persistent, long-running processes (`docker/run-consumer.sh ordo.automation.campaign.dispatch` / `...campaign.dispatch_bulk` / `...visitor.aggregate` / `...segment.audience_size` / `...background_job` / `...email`, with `autorestart=true`), so there's no point in cron *also* firing them (it would duplicate the real consumer process and waste cycles).
- `docker/run-magento-cron.sh` separately loops `bin/magento cron:run` every 60s — this handles the module's regular cron jobs (e.g. `Cron\PrunePendingPopups`), independent of the queue consumers.
- All three scripts loop-wait until `bin/magento`/`env.php` actually exist (in case of a freshly built image before Magento is installed), so they safely survive `docker compose up -d --build` against an empty `magento/`.

After a fresh Magento install (`setup:install`/`setup:upgrade`), `docker compose restart php` is enough for the entrypoint to append `cron_consumers_runner` and for supervisord to start keeping the consumers alive. Check `bin/magento queue:consumers:list` — it should show `ordo.automation.campaign.dispatch`, `ordo.automation.visitor.aggregate`, `ordo.automation.segment.audience_size` and `ordo.automation.background_job` (the last two need `consumer-segment-audience-size` / `consumer-background-job` in the sandbox's `supervisord.conf`; an image built before they were added needs `docker compose up -d --build php`).

Incidentally, `docker-compose.yml`'s `db` service now has `--log_bin_trust_function_creators=1` permanently in its `command`, so `SET GLOBAL log_bin_trust_function_creators = 1;` no longer needs to be manually reapplied after every DB container restart before `setup:upgrade`.

`CampaignDispatcher` also caches the "which campaigns are active for a given trigger" lookup (tag cache `CampaignDispatcher::CACHE_TAG`, cleared on campaign/trigger save/delete — see `Controller/Adminhtml/Campaign/Save.php`, `Delete.php`, `CampaignRepository.php`, `CampaignTriggerRepository.php`). If a campaign "doesn't see" a newly changed trigger during manual testing, check first whether the cache actually got cleared (`bin/magento cache:flush` as a workaround if something didn't).

## Integration tests (`Test/Integration/`) — real DI, real database, no mocks

`Test/Unit/` mocks every collaborator — it proves the logic is correct, not that the mechanism actually works as a whole. `Test/Integration/` uses the approach from the `magento-testing:magento-integration-test-lite` skill: a real bootstrap of the fully installed Magento application (`app/bootstrap.php` + `Bootstrap::create`), real DI, a real dev database — without a second install into `dev/tests/integration` and **without transactional rollback**. That means every test cleans up after itself in `tearDown()` (deletes created campaigns/customers/rules/coupons/tags) — if you write a new integration test, add cleanup there, or you'll permanently litter the dev database.

Three files, different scope:

- `CampaignDispatchScenarioTest.php` — the dispatcher engine from every angle: every condition type, every action type (except `send_email`, see below), ANDed conditions, unknown condition/action type (fail-closed), delayed actions + resumption via `Cron\RunScheduledCampaignActions` (rewinds `run_at` instead of waiting real time), campaigns with multiple triggers, the trigger→campaigns cache (proves it's stale-capable and that invalidation works). Calls `CampaignDispatcher::dispatch()` directly — **deliberately bypasses observers and the queue**, to test the engine in isolation from transport.
- `CampaignQueueWiringTest.php` — proves what that file skips: a real Magento event (`customer_register_success`) actually reaches our observer (`etc/events.xml`), the observer actually publishes to the queue (`etc/communication.xml`/`etc/queue*.xml`), and `bin/magento queue:consumers:start ordo.automation.campaign.dispatch --max-messages=1` (run as a real subprocess, since this environment only has DB-queue, not RabbitMQ) actually consumes the message and triggers dispatch.
- `CampaignSendEmailActionTest.php` — the one place where something is faked: `SendEmail` calls a real `TransportBuilder`, which would actually send an email / require a registered email template. Only the tail end, `TransportBuilder::getTransport()`, is swapped out (the `RecordingTransportBuilder` class in the same file) — the rest of the dependencies (`CustomerRepositoryInterface`, `StoreManagerInterface`) are real.
- `CampaignVisitorPopupScenarioTest.php` — the anonymous visitor path (Phase 5/7): real aggregation of `ordo_visitor_event` → `ordo_visitor_tag` without login, real dispatch of the `visitor_tag_added` trigger, real `visitor_tag` condition, real `popup` action → a real `ordo_pending_popup` row, plus a test against the real database that `UPDATE ... WHERE delivered_at IS NULL` actually prevents double delivery (not a mocked SQL builder).

### Running them

**Important since the supervisord consumer automation (see the section above): stop both persistent consumers before running integration tests, or the tests will hang forever.** `CampaignQueueWiringTest` and `CampaignVisitorPopupScenarioTest::drainPendingMessages()` publish a message and then start `bin/magento queue:consumers:start <topic> --max-messages=1` themselves as a subprocess, waiting for it to consume *that specific* message. If a persistent supervisord consumer (`consumer-campaign-dispatch`/`consumer-visitor-aggregate`) is also running in the background, it eats the message first — the test's subprocess then waits for a message that's already gone, and hangs indefinitely (encountered and fixed: two hung `phpunit` runs had to be manually killed with `kill -9` by PID from `/proc/[0-9]*/cmdline`, since `ps`/`pkill` aren't in this image).

```bash
cd /Users/michalper/Projects/magento-ordo-test
docker compose up -d
docker compose exec php sh -c "rm -rf vendor/michalper/ordo && composer update michalper/ordo"

# stop the persistent consumers while running integration tests
docker compose exec php supervisorctl stop consumer-campaign-dispatch consumer-campaign-dispatch-bulk consumer-visitor-aggregate consumer-segment-audience-size consumer-background-job consumer-email

# from the Magento directory (not the module!) — requires --bootstrap app/bootstrap.php, otherwise BP doesn't exist
docker compose exec php vendor/bin/phpunit --bootstrap app/bootstrap.php \
    vendor/michalper/ordo/Test/Integration

# start them back up after the tests
docker compose exec php supervisorctl start consumer-campaign-dispatch consumer-campaign-dispatch-bulk consumer-visitor-aggregate consumer-segment-audience-size consumer-background-job consumer-email
```

Requires this environment's working `app/etc/env.php` (database, cache) — this isn't stateless, the tests actually connect to the dev database. `CampaignQueueWiringTest` additionally runs `bin/magento` as a subprocess (`exec()`), so PHP in the container needs permission to run shell commands.

## MFTF — from saving a trigger to a real effect

- `AdminCreateMultiTriggerCampaignTest.xml` — triggers only (multi-trigger support).
- `AdminCreateCampaignWithConditionsAndActionsTest.xml` — same, for conditions and actions (previously untested in MFTF).
- `AdminCampaignScenarioEndToEndTest.xml` — **the only test in the whole module that answers "does this actually make sense and work" with no shortcuts**: builds a scenario in the admin (trigger=`order_placed`, condition=`order_total_gte`, action=`generate_coupon` — chosen because it has real, visible UI in the admin; `add_tag`/`send_email` have no grid at all), a real customer performs a real storefront checkout, `queue:consumers:start ordo.automation.campaign.dispatch --max-messages=1` processes the message (again: no RabbitMQ in this environment), and finally checks in Marketing → Cart Price Rules → Manage Coupon Codes that the coupon **is actually there**.

### Running MFTF in this environment — real pitfalls, all encountered and fixed

This environment **has no real webserver** — `docker-compose.yml`'s `php` service runs `command: sleep infinity`, so someone (us) has to manually start the PHP built-in server before every `mftf run:test`. Pitfalls encountered and fixed, in order of discovery:

1. **No server at all** → `curl` to `localhost:8080` from the php container got "connection refused". Start it manually:

   ```bash
   docker compose exec -d -e PHP_CLI_SERVER_WORKERS=8 php sh -c "cd /var/www/magento/dev/tests/acceptance/utils && exec php -S 0.0.0.0:8080 -t /var/www/magento/pub /tmp/router.php"
   ```

   **`PHP_CLI_SERVER_WORKERS=8` is mandatory** — without it the PHP built-in server handles one request at a time, while Selenium/Chrome fires many parallel requests (JS/CSS/AJAX) — without workers the admin page renders with truncated assets (`Uncaught SyntaxError`, RequireJS `Script error`) or hangs for a 60s timeout.
   **Check that the port actually freed up before restarting** — `docker compose exec` doesn't kill the old process automatically; if `php -S` is already listening on 8080, the next run silently fails to bind, and the OLD process (with a different config) keeps serving traffic, which looks like "my change didn't work". Kill it manually by scanning `/proc/[0-9]*/cmdline` (no `pgrep`/`ps` in this image) before starting a new one.
2. **Static assets generated on the fly** (`app mode: default`) make problem #1 worse even with workers — every request to an undeployed file under `pub/static/` triggers LESS/JS compilation. Deploy once at environment startup:

   ```bash
   bin/magento setup:static-content:deploy -f en_US -a adminhtml
   bin/magento setup:static-content:deploy -f en_US -a frontend
   ```

3. **`<magentoCLI>` in MFTF tests returned HTTP 404** — `.env` had no `MAGENTO_CLI_COMMAND_PATH`/`MAGENTO_CLI_COMMAND_PARAMETER` at all (without them MFTF POSTs to an empty base URL). Added to `dev/tests/acceptance/.env`:

   ```bash
   MAGENTO_CLI_COMMAND_PATH=cli-bridge/a/b/command.php
   MAGENTO_CLI_COMMAND_PARAMETER=command
   ```

   **This path MUST be exactly 3 directories deep under `pub/`** — `dev/tests/acceptance/utils/command.php` computes `bin/magento` as `../../../../bin/magento` (4×`../`) **relative to the CWD, which the PHP built-in server sets to docroot + the requested URL's directory**, not to the file's actual location (even if the file is a symlink, even if the server started with a different CWD). With docroot=`pub/`, 3 levels of nesting + 4×`../` lands exactly on Magento's root directory. The symlink has to be created manually (it's not in git, since it lives under the test environment's `pub/`, not in the module repo):

   ```bash
   mkdir -p /var/www/magento/pub/cli-bridge/a/b
   ln -sf /var/www/magento/dev/tests/acceptance/utils/command.php /var/www/magento/pub/cli-bridge/a/b/command.php
   ```

4. **"Update by Schedule" indexers hide freshly created test data** — a product created via `<createData entity="SimpleProduct2">` isn't "salable"/addable to cart until the stock/price indexers recalculate. Instead of forcing `indexer:reindex` in every test (which additionally fails the whole step if OpenSearch happens to be down, since `catalogsearch_fulltext` cascades), set this once globally:

   ```bash
   bin/magento indexer:set-mode realtime cataloginventory_stock catalog_product_price catalog_product_attribute catalog_category_product catalog_product_category
   ```

   (deliberately WITHOUT `catalogsearch_fulltext` — this test doesn't need it, and it requires a live OpenSearch).

5. **`vendor/bin/mftf generate:tests` failed outright** with `Suite Data Parser Error: Cannot retrieve API token with credentials.: Could not resolve host: varnish` — `dev/tests/acceptance/.env`'s `MAGENTO_BASE_URL`/`MAGENTO_BACKEND_BASE_URL` both pointed at `http://varnish:8080/`, a leftover from Magento's own `.env.example` template (assumes a docker-compose setup with a real `varnish` service) that was never corrected for this sandbox, which has no such container running by default. Fixed by pointing both at `http://php:8080/` instead — **but this only works for `generate:tests`** (run from inside the `php` container, which can reach itself at that address). `run:test`'s real browser navigation happens from the separate `selenium` container, which needs a **docker-network-reachable hostname**, not `localhost` — `http://php:8080/` (the `php` service's own compose name) works for both. Confirmed this had been silently broken for a while: it reproduces identically on `AdminCreateMultiTriggerCampaignTest`, a test this file already documented as "passes reliably."

6. **A full real-checkout MFTF test (`PlaceOrderWithLoggedUserActionGroup`) got stuck on `selectShippingMethod`** — `CheckoutShippingMethodsSection.checkShippingMethodByName('')`'s XPath found no `<td>` at all. This sandbox's Magento instance had no shipping carrier enabled at all (`carriers/flatrate/active` unset). Fixed once, globally:

   ```bash
   bin/magento config:set carriers/flatrate/active 1
   bin/magento config:set carriers/flatrate/price 5.00
   ```

7. **Codeception's `see($text, $selector)` (the real W3C WebDriver `findElement` command) intermittently reports "Element ... was not found" for an element a plain `executeJS` call just appended to `document.body`**, even though a throwaway diagnostic `executeJS` step (`!!document.getElementById(...)`) confirms, at that exact point in the test, that the element genuinely exists in the live DOM. Root cause not identified (a WebDriver-vs-JS-engine DOM-view discrepancy of some kind — possibly specific to this environment's Selenium/ChromeDriver version). Workaround: read the element back via `executeJS` (`document.getElementById(id)?.innerHTML`) and assert on that string with `assertStringContainsString`/`assertEquals`, instead of `<see>`, whenever a test injects its own throwaway container via `executeJS` (as opposed to asserting against real page markup Magento itself rendered, where `<see>` has always worked fine in every other test in this suite).

**Known, unresolved issue: random `tab crashed` / `Operation timed out` in Chrome/Selenium.** This host has a lot of other, unrelated Docker projects installed (visible in `docker stats` — one container alone took 66% of Docker's memory limit), so `db`/`opensearch` regularly get OOM-killed (exit 137), and Selenium's Chrome sessions crash at a random, unpredictable point in the test (sometimes on the first step, sometimes right before the finish line). This is **not a bug in the module's code or in the test itself** — `AdminCreateMultiTriggerCampaignTest` and `AdminCreateCampaignWithConditionsAndActionsTest` (purely admin-side, shorter) pass reliably after these fixes; `AdminCampaignScenarioEndToEndTest` (long, real checkout) got further with each successive attempt (as far as selecting the `generate_coupon` action) without a single real logic error, but never fully completed due to host memory exhaustion. To actually finish verifying this test: either free up host memory (stop other, currently unneeded Docker projects), or run it in a less loaded environment/CI.

Running it:

```bash
docker compose exec php vendor/bin/mftf generate:tests AdminCampaignScenarioEndToEndTest AdminCreateCampaignWithConditionsAndActionsTest AdminCreateMultiTriggerCampaignTest
docker compose exec php vendor/bin/mftf run:test AdminCampaignScenarioEndToEndTest AdminCreateCampaignWithConditionsAndActionsTest AdminCreateMultiTriggerCampaignTest
```

### MFTF in real CI (GitHub Actions, `.github/workflows/mftf.yml`) — different pitfalls than the local sandbox

This workflow has its own, real nginx+PHP-FPM stack (not `php -S`) — so the local pitfalls above (workers, cli-bridge symlink, indexers) are already solved differently there and baked permanently into the workflow. The following three turned out to be specific to a real, fresh `setup:install` on GitHub Actions and had no equivalent in this sandbox — each has a full explanation as a comment at the relevant step in `mftf.yml`, here's just the summary:

1. **"Add Secret Key to URLs" (`admin/security/use_form_key`) is ON by default** on a fresh Magento (`vendor/magento/module-store/etc/config.xml`) — every `amOnPage("admin/...")` without a secret `?key=` in the URL (i.e. every literal navigation in an MFTF test, as opposed to clicking a link Magento rendered) got a silent 302 to the Dashboard, no error message. Tracked down via a curl-repro step in the workflow (the `Location:` header contained `/key/<hash>/`). Fixed: `bin/magento config:set admin/security/use_form_key 0` in the "Install Magento" step.
2. **`<valueMap>` directly in `<field><settings>` and `<settings><componentType>container</componentType></settings>` in `<container name="record">` break the XSD** (`Magento_Ui:etc/ui_configuration.xsd`) — Magento returns this as a 500 (`LocalizedException`, "The XML ... is invalid"), not as something visible in the browser/Selenium. `valueMap` is only allowed under `<formElements><checkbox><settings>`; `<container>` passes straight from `<argument>` to `<field>` children, with no `<settings>` of its own — verified against real core examples (`module-backend`'s `design_config_form.xml`).
3. **`sendmail_path` with an unquoted value containing `=` gets truncated by PHP's INI parser** at the first internal `=` — `mhsendmail --smtp-addr=127.0.0.1:1025` in practice reached PHP as a bare `mhsendmail --smtp-addr` (no address, no further flags), which also broke Symfony Mailer's `SendmailTransport` (requires literal `-bs` or `-t` in the flags). Fixed by quoting the whole value: `sendmail_path = "/usr/local/bin/mhsendmail --smtp-addr=127.0.0.1:1025 -t"`.
4. **`queue:consumers:start --max-messages=N` BLOCKS by default** (`CallbackInvoker::invoke()`, `sleep(1)` in a loop, `maxIdleTime` defaults to `PHP_INT_MAX`) until N messages show up in the queue — it doesn't return early just because no more are coming. A test asking for more messages than are actually queued (e.g. to "drain" a leftover message from another test in the same job — there's no consumer running in the background between MFTF tests here) hangs until the HTTP CLI-bridge (magentoCLI goes through `command.php` under nginx+PHP-FPM, not directly) gets a 504 from the proxy. Fixed once, globally: `bin/magento setup:config:set --consumers-wait-for-messages=0 -n` in the "Install Magento" step (`Magento\MessageQueue\Setup\ConfigOptionsList` — this is deployment config in `env.php`, not a regular `config:set`) — the consumer then returns once the queue is empty instead of waiting.
5. **`customer_save_after`'s `getCustomer()` does NOT guarantee `CustomerInterface`** — in practice (confirmed by a real TypeError in the log) it's always the legacy `Magento\Customer\Model\Customer` (actually its `\Interceptor`), which extends `AbstractModel`/`DataObject` and does not implement `Api\Data\CustomerInterface`. Type-hinting `CustomerInterface $customer` against that object throws a `TypeError` at runtime (`Observer\EvaluateCustomerScoreRules`, see commit). Safe workaround: don't trust the event's type, fetch a real `CustomerInterface` via `CustomerRepositoryInterface::getById((int) $eventCustomer->getId())`.
