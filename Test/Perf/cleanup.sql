-- Removes exactly the rows seed.sql inserted (found by their markers, see seed.sql) plus any
-- ordo_* rows that crons or measurements created for them while the data was in place.
-- Run through perf-seed.sh cleanup, never by hand: the script appends generated statements
-- after this file (see the end of it).
--
-- Rows found only through a reference to a seeded id (a quote or message of a seeded customer,
-- an ordo_* row pointing at a seeded order) are deleted only when they were inserted after the
-- seed, i.e. their id is at or past the AUTO_INCREMENT saved in perf_seed_state. The sandbox
-- has leftover rows pointing at long-deleted customers/orders whose ids the seed reuses; those
-- are pre-existing data and stay.

SET SESSION sql_log_bin = 0;
SET SESSION transaction_isolation = 'READ-COMMITTED';

-- Empty when a seed failed before writing it: then nothing is restricted by id.
CREATE TABLE IF NOT EXISTS perf_seed_state (
    -- general_ci like Magento's own tables (compared with mview_state.view_id on cleanup)
    k VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL PRIMARY KEY,
    v BIGINT NOT NULL
) ENGINE = InnoDB;

-- Staging tables a failed seed may have left behind.
DROP TABLE IF EXISTS perf_tmp_seq, perf_tmp_customer, perf_tmp_category, perf_tmp_order, perf_tmp_order_total,
    perf_tmp_quote;

SET @ai_quote = COALESCE((SELECT v FROM perf_seed_state WHERE k = 'ai:quote'), 0);
SET @ai_message = COALESCE((SELECT v FROM perf_seed_state WHERE k = 'ai:ordo_message_log'), 0);
SET @ai_visitor_event = COALESCE((SELECT v FROM perf_seed_state WHERE k = 'ai:ordo_visitor_event'), 0);

CREATE TEMPORARY TABLE perf_del_customer (id INT UNSIGNED NOT NULL PRIMARY KEY);
INSERT INTO perf_del_customer SELECT entity_id FROM customer_entity WHERE email LIKE '%@perf.seed';

CREATE TEMPORARY TABLE perf_del_product (id INT UNSIGNED NOT NULL PRIMARY KEY);
INSERT INTO perf_del_product SELECT entity_id FROM catalog_product_entity WHERE sku LIKE 'PERF-%';

CREATE TEMPORARY TABLE perf_del_category (id INT UNSIGNED NOT NULL PRIMARY KEY);
INSERT INTO perf_del_category
SELECT DISTINCT v.entity_id
FROM catalog_category_entity_varchar v
JOIN eav_attribute a ON a.attribute_id = v.attribute_id AND a.attribute_code = 'name'
JOIN eav_entity_type et ON et.entity_type_id = a.entity_type_id AND et.entity_type_code = 'catalog_category'
WHERE v.store_id = 0 AND v.value LIKE 'PERF Category %';

CREATE TEMPORARY TABLE perf_del_order (id INT UNSIGNED NOT NULL PRIMARY KEY);
INSERT INTO perf_del_order SELECT entity_id FROM sales_order WHERE increment_id LIKE 'PERF-%';

CREATE TEMPORARY TABLE perf_del_quote (id INT UNSIGNED NOT NULL PRIMARY KEY);
INSERT INTO perf_del_quote
SELECT entity_id FROM quote WHERE customer_note = 'PERF-SEED' OR customer_email LIKE '%@perf.seed'
UNION
SELECT q.entity_id FROM quote q JOIN perf_del_customer c ON c.id = q.customer_id WHERE q.entity_id >= @ai_quote;

CREATE TEMPORARY TABLE perf_del_message (id INT UNSIGNED NOT NULL PRIMARY KEY);
INSERT INTO perf_del_message
SELECT entity_id FROM ordo_message_log WHERE provider_message_id LIKE 'PERF-%' OR to_address LIKE '%@perf.seed'
UNION
SELECT m.entity_id FROM ordo_message_log m JOIN perf_del_customer c ON c.id = m.customer_id WHERE m.entity_id >= @ai_message;

CREATE TEMPORARY TABLE perf_del_segment (id INT UNSIGNED NOT NULL PRIMARY KEY);
INSERT INTO perf_del_segment SELECT entity_id FROM ordo_segment WHERE name LIKE 'PERF %';

CREATE TEMPORARY TABLE perf_del_campaign (id INT UNSIGNED NOT NULL PRIMARY KEY);
INSERT INTO perf_del_campaign SELECT entity_id FROM ordo_campaign WHERE name LIKE 'PERF %';

-- Everything below runs with foreign key checks off: letting InnoDB cascade (or check) half a
-- million parent rows one by one takes many minutes. The big children are deleted explicitly
-- here; perf-seed.sh then deletes, with checks back on, whatever rarer child rows (invoice,
-- shipment, wishlist, ...) a measurement created under any seeded parent, so those cascade.
SET SESSION foreign_key_checks = 0;

DELETE t FROM sales_order_item t JOIN perf_del_order d ON d.id = t.order_id;
DELETE t FROM sales_order_address t JOIN perf_del_order d ON d.id = t.parent_id;
DELETE t FROM sales_order_payment t JOIN perf_del_order d ON d.id = t.parent_id;
DELETE t FROM sales_order_status_history t JOIN perf_del_order d ON d.id = t.parent_id;
DELETE t FROM sales_order_grid t JOIN perf_del_order d ON d.id = t.entity_id;

DELETE t FROM quote_item t JOIN perf_del_quote d ON d.id = t.quote_id;

DELETE t FROM customer_address_entity t JOIN perf_del_customer d ON d.id = t.parent_id;
DELETE t FROM customer_grid_flat t JOIN perf_del_customer d ON d.id = t.entity_id;

DELETE t FROM catalog_product_entity_int t JOIN perf_del_product d ON d.id = t.entity_id;
DELETE t FROM catalog_product_entity_varchar t JOIN perf_del_product d ON d.id = t.entity_id;
DELETE t FROM catalog_product_entity_decimal t JOIN perf_del_product d ON d.id = t.entity_id;
DELETE t FROM catalog_product_entity_text t JOIN perf_del_product d ON d.id = t.entity_id;
DELETE t FROM catalog_product_entity_datetime t JOIN perf_del_product d ON d.id = t.entity_id;
DELETE t FROM catalog_product_website t JOIN perf_del_product d ON d.id = t.product_id;
DELETE t FROM cataloginventory_stock_item t JOIN perf_del_product d ON d.id = t.product_id;
DELETE t FROM cataloginventory_stock_status t JOIN perf_del_product d ON d.id = t.product_id;
DELETE t FROM catalog_category_product t JOIN perf_del_product d ON d.id = t.product_id;
DELETE t FROM catalog_category_product t JOIN perf_del_category d ON d.id = t.category_id;
DELETE t FROM catalog_category_entity_int t JOIN perf_del_category d ON d.id = t.entity_id;
DELETE t FROM catalog_category_entity_varchar t JOIN perf_del_category d ON d.id = t.entity_id;

-- The biggest ordo_* table, in one pass over its primary key range (the generic per-column
-- deletes appended by perf-seed.sh then find nothing left here).
DELETE FROM ordo_visitor_event
WHERE entity_id >= @ai_visitor_event
  AND (visitor_id LIKE 'perf-%' OR customer_id IN (SELECT id FROM perf_del_customer));

DELETE t FROM ordo_message_log_event t JOIN perf_del_message d ON d.id = t.message_log_id;
DELETE t FROM ordo_message_log t JOIN perf_del_message d ON d.id = t.entity_id;

DELETE t FROM sales_order t JOIN perf_del_order d ON d.id = t.entity_id;
DELETE t FROM quote t JOIN perf_del_quote d ON d.id = t.entity_id;
DELETE t FROM customer_entity t JOIN perf_del_customer d ON d.id = t.entity_id;
DELETE t FROM catalog_product_entity t JOIN perf_del_product d ON d.id = t.entity_id;
DELETE t FROM catalog_category_entity t JOIN perf_del_category d ON d.id = t.entity_id;
DELETE t FROM ordo_segment t JOIN perf_del_segment d ON d.id = t.entity_id;
DELETE t FROM ordo_campaign t JOIN perf_del_campaign d ON d.id = t.entity_id;

-- perf-seed.sh appends here what cleanup-generate.sql prints (see that file).
