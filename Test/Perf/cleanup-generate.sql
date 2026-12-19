-- Prints the statements perf-seed.sh cleanup runs after cleanup.sql, in the same session:
--
-- 1. With foreign key checks on, a DELETE (or SET NULL, matching the constraint) for every table
--    with a foreign key to a seeded parent, so rare child rows a measurement created cascade.
-- 2. One DELETE per ordo_* table and marker column, so rows that crons or measurements wrote for
--    seeded customers/orders/quotes/products while the data was in place go too - limited to
--    rows inserted after the seed (id at or past the AUTO_INCREMENT saved in perf_seed_state),
--    see cleanup.sql for why.
-- 3. The root category's children_count put back, the indexer changelog rows the seed and the
--    cleanup produced removed, and every saved AUTO_INCREMENT put back.
-- 4. DROP TABLE perf_seed_state.

-- Empty when a seed failed before writing it: then nothing is restricted by id or restored.
CREATE TABLE IF NOT EXISTS perf_seed_state (
    -- general_ci like Magento's own tables (compared with mview_state.view_id on cleanup)
    k VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL PRIMARY KEY,
    v BIGINT NOT NULL
) ENGINE = InnoDB;

SELECT 'SET SESSION foreign_key_checks = 1;';

SELECT CONCAT(IF(rc.delete_rule = 'SET NULL', 'UPDATE `', 'DELETE t FROM `'), k.table_name, '` t JOIN perf_del_',
              CASE k.referenced_table_name
                  WHEN 'customer_entity' THEN 'customer'
                  WHEN 'catalog_product_entity' THEN 'product'
                  WHEN 'catalog_category_entity' THEN 'category'
                  WHEN 'sales_order' THEN 'order'
                  WHEN 'quote' THEN 'quote'
                  WHEN 'ordo_segment' THEN 'segment'
                  WHEN 'ordo_campaign' THEN 'campaign'
                  ELSE 'message'
              END,
              ' d ON d.id = t.`', k.column_name, '`',
              IF(rc.delete_rule = 'SET NULL', CONCAT(' SET t.`', k.column_name, '` = NULL'), ''), ';')
FROM information_schema.referential_constraints rc
JOIN information_schema.key_column_usage k
  ON k.constraint_schema = rc.constraint_schema AND k.constraint_name = rc.constraint_name AND k.table_name = rc.table_name
WHERE rc.constraint_schema = DATABASE()
  AND k.referenced_table_name IN ('customer_entity', 'catalog_product_entity', 'catalog_category_entity', 'sales_order',
                                  'quote', 'ordo_segment', 'ordo_campaign', 'ordo_message_log')
ORDER BY k.table_name, k.column_name;

SELECT CONCAT(g.stmt,
              COALESCE(CONCAT(IF(g.stmt LIKE '% WHERE %', ' AND ', ' WHERE '), 't.`', g.pk, '` >= ', s.v), ''),
              ';')
FROM (
    SELECT c.table_name AS tbl,
           pk.column_name AS pk,
           CASE
               WHEN c.column_name IN ('visitor_id', 'sku', 'to_address', 'guest_email') THEN
                   CONCAT('DELETE t FROM `', c.table_name, '` t WHERE t.`', c.column_name, '` LIKE ',
                          CASE c.column_name
                              WHEN 'visitor_id' THEN '''perf-%'''
                              WHEN 'sku' THEN '''PERF-%'''
                              ELSE '''%@perf.seed'''
                          END)
               ELSE
                   CONCAT('DELETE t FROM `', c.table_name, '` t JOIN perf_del_',
                          CASE
                              WHEN c.column_name IN ('customer_id', 'referred_customer_id', 'referrer_customer_id') THEN 'customer'
                              WHEN c.column_name IN ('order_id', 'trigger_order_id') THEN 'order'
                              WHEN c.column_name = 'quote_id' THEN 'quote'
                              WHEN c.column_name = 'product_id' THEN 'product'
                              WHEN c.column_name = 'segment_id' THEN 'segment'
                              WHEN c.column_name = 'campaign_id' THEN 'campaign'
                              ELSE 'message'
                          END,
                          ' d ON d.id = t.`', c.column_name, '`')
           END AS stmt
    FROM information_schema.columns c
    LEFT JOIN information_schema.columns pk
           ON pk.table_schema = c.table_schema AND pk.table_name = c.table_name AND pk.extra LIKE '%auto_increment%'
    WHERE c.table_schema = DATABASE()
      AND c.table_name LIKE 'ordo\_%'
      AND c.column_name IN ('customer_id', 'referred_customer_id', 'referrer_customer_id', 'order_id',
                            'trigger_order_id', 'quote_id', 'product_id', 'segment_id', 'campaign_id',
                            'message_log_id', 'visitor_id', 'sku', 'to_address', 'guest_email')
) g
LEFT JOIN perf_seed_state s ON s.k = CONCAT('ai:', g.tbl)
ORDER BY g.tbl, g.stmt;

SELECT CONCAT('UPDATE catalog_category_entity SET children_count = ', c.v, ' WHERE entity_id = ', r.v, ';')
FROM perf_seed_state r
JOIN perf_seed_state c ON c.k = 'root_children_count'
WHERE r.k = 'root_category_id';

-- Indexer changelog rows Magento's triggers wrote while seeding and cleaning up - unless the
-- indexer cron already consumed some of them (the view's version moved past the saved value), in
-- which case they stay and the next indexer run deals with them.
SELECT CONCAT('DELETE FROM `', SUBSTRING(s.k, 4), '` WHERE version_id >= ', s.v, ';')
FROM perf_seed_state s
WHERE s.k LIKE 'ai:%\_cl'
  AND NOT EXISTS (SELECT 1 FROM mview_state ms WHERE CONCAT(ms.view_id, '_cl') = SUBSTRING(s.k, 4) AND ms.version_id >= s.v);

SELECT CONCAT('ALTER TABLE `', SUBSTRING(k, 4), '` AUTO_INCREMENT = ', v, ';')
FROM perf_seed_state
WHERE k LIKE 'ai:%';

SELECT 'DROP TABLE perf_seed_state;';
