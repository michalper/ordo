#!/usr/bin/env bash
# Large-store seed dataset for performance measurements - see README.md next to this file.
#
#   [SCALE=1] Test/Perf/perf-seed.sh seed   insert the dataset
#   Test/Perf/perf-seed.sh cleanup          remove exactly the seeded rows, restore AUTO_INCREMENTs
#   Test/Perf/perf-seed.sh counts           row count + AUTO_INCREMENT of every table it can touch
#
# Talks to the sandbox's MySQL through docker compose (SANDBOX, default: magento-ordo-test next
# to this repo's checkout). Set MYSQL_CMD to use any other client instead, e.g.
#   MYSQL_CMD="mysql -h127.0.0.1 -P43306 -uroot -proot magento"
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
SANDBOX=${SANDBOX:-$here/../../../magento-ordo-test}
SCALE=${SCALE:-1}

# Core tables the seed writes to (their AUTO_INCREMENTs are saved and restored, and `counts`
# reports them). Every ordo_* table is covered automatically.
core_tables="customer_entity,customer_address_entity,customer_grid_flat,catalog_category_entity,\
catalog_category_entity_int,catalog_category_entity_varchar,catalog_category_product,catalog_product_entity,\
catalog_product_entity_int,catalog_product_entity_varchar,catalog_product_entity_decimal,catalog_product_website,\
cataloginventory_stock_item,cataloginventory_stock_status,sales_order,sales_order_item,sales_order_address,\
sales_order_payment,sales_order_grid,quote,quote_item"

db() {
    if [ -n "${MYSQL_CMD:-}" ]; then
        # shellcheck disable=SC2086 # MYSQL_CMD is a full command line on purpose
        $MYSQL_CMD --batch --skip-column-names "$@"
    else
        docker compose -f "$SANDBOX/docker-compose.yml" exec -T -e MYSQL_PWD=root db \
            mysql -uroot --batch --skip-column-names "$@" magento
    fi
}

# Bulk inserts/deletes of millions of rows crawl with MySQL's default 128 MB buffer pool and
# 100 MB redo log (cleanup took 16 minutes). Raise both to 1 GB for the duration of the command
# and put the original values back when it exits, however it exits. PERF_TUNE=0 skips this.
tune_innodb() {
    [ "${PERF_TUNE:-1}" = "1" ] || return 0
    local original
    original=$(db -e "SELECT CONCAT(@@GLOBAL.innodb_buffer_pool_size, ' ', @@GLOBAL.innodb_redo_log_capacity)")
    read -r orig_pool orig_redo <<<"$original"
    trap restore_innodb EXIT
    db -e "SET GLOBAL innodb_buffer_pool_size = GREATEST($orig_pool, 1073741824),
                  GLOBAL innodb_redo_log_capacity = GREATEST($orig_redo, 1073741824)"
}

restore_innodb() {
    db -e "SET GLOBAL innodb_buffer_pool_size = $orig_pool, GLOBAL innodb_redo_log_capacity = $orig_redo" ||
        echo "Could not restore innodb_buffer_pool_size=$orig_pool / innodb_redo_log_capacity=$orig_redo" >&2
}

seed() {
    if ! [[ $SCALE =~ ^[0-9]+([.][0-9]+)?$ ]]; then
        echo "SCALE must be a number, got '$SCALE'" >&2
        exit 1
    fi
    local present
    present=$(db -e "SELECT (SELECT COUNT(*) FROM information_schema.tables
                             WHERE table_schema = DATABASE() AND table_name = 'perf_seed_state')
                          + (SELECT COUNT(*) FROM customer_entity WHERE email LIKE '%@perf.seed')")
    if [ "$present" != "0" ]; then
        echo "Seeded data (or a failed seed) is already present - run '$0 cleanup' first." >&2
        exit 1
    fi
    tune_innodb
    local start=$SECONDS
    { echo "SET @scale = $SCALE, @perf_tables = '$core_tables';"; cat "$here/seed.sql"; } | db
    echo "Seeded (SCALE=$SCALE) in $((SECONDS - start))s."
}

cleanup() {
    tune_innodb
    local start=$SECONDS generated
    generated=$(db < "$here/cleanup-generate.sql")
    { cat "$here/cleanup.sql"; echo "$generated"; } | db
    echo "Cleaned up in $((SECONDS - start))s."
}

counts() {
    { echo "SET @perf_tables = '$core_tables';"; cat "$here/counts.sql"; } | db
}

case "${1:-}" in
    seed) seed ;;
    cleanup) cleanup ;;
    counts) counts ;;
    *)
        echo "Usage: [SCALE=1] $0 seed | $0 cleanup | $0 counts" >&2
        exit 1
        ;;
esac
