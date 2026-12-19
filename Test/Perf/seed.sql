-- Large-store seed dataset for performance measurements. Run through perf-seed.sh, never by
-- hand: the script prepends `SET @scale = ...; SET @perf_tables = '...';` and refuses to run
-- when seeded rows already exist.
--
-- Set-based only (INSERT ... SELECT from a numbers table), so the full set loads in a few
-- minutes. Randomness is CRC32 of the row number, so every run with the same SCALE produces
-- the same data.
--
-- Every seeded row carries a marker cleanup.sql deletes by:
--   customers        email        perf-<n>@perf.seed
--   guests (orders, quotes)       perf-guest-...@perf.seed
--   products         sku          PERF-<n>
--   categories       name         PERF Category <n>
--   orders           increment_id PERF-<n>
--   quotes           customer_note PERF-SEED
--   visitor events   visitor_id   perf-v<n>
--   message log      provider_message_id PERF-<n>
--   segments, campaigns  name     PERF ...

SET SESSION foreign_key_checks = 0;
SET SESSION unique_checks = 0;
SET SESSION sql_log_bin = 0;
SET SESSION information_schema_stats_expiry = 0;
SET SESSION transaction_isolation = 'READ-COMMITTED';

-- Sizes (SCALE = 1 is the size AGENTS.md "Performance rules" asks for).
SET @scale = GREATEST(0.001, @scale);
SET @n_cust = GREATEST(100, ROUND(50000 * @scale));
SET @n_prod = GREATEST(50, ROUND(20000 * @scale));
SET @n_ord = GREATEST(100, ROUND(500000 * @scale));
SET @n_quote = GREATEST(60, ROUND(60000 * @scale));
SET @n_ve = GREATEST(500, ROUND(1000000 * @scale));
SET @n_vis = GREATEST(50, ROUND(@n_ve / 5));
SET @n_msg = GREATEST(100, ROUND(300000 * @scale));
SET @n_buy = ROUND(@n_cust * 0.7);
SET @n_loyal = GREATEST(1, ROUND(@n_cust * 0.1));
SET @n_b2b = GREATEST(1, ROUND(@n_cust * 0.02));
SET @n_qc = ROUND(@n_cust * 0.5);
SET @n_max = GREATEST(@n_cust, @n_prod, @n_ord, @n_quote, @n_ve, @n_msg, 200);

-- State: AUTO_INCREMENT of every table seeded (or possibly written by crons while the data is
-- in place) before anything is inserted, so cleanup can put them back exactly. That includes
-- the indexer changelog tables (*_cl) Magento's own triggers write to for every customer and
-- product row inserted here. Creating it fails if a previous seed was never cleaned up.
CREATE TABLE perf_seed_state (
    -- general_ci like Magento's own tables (compared with mview_state.view_id on cleanup)
    k VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL PRIMARY KEY,
    v BIGINT NOT NULL
) ENGINE = InnoDB;
INSERT INTO perf_seed_state (k, v)
SELECT CONCAT('ai:', table_name), auto_increment
FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND auto_increment IS NOT NULL
  AND (FIND_IN_SET(table_name, @perf_tables) > 0 OR table_name LIKE 'ordo\_%' OR table_name LIKE '%\_cl');

-- First seeded id = the table's AUTO_INCREMENT, or past any orphaned row in a grid/stock table
-- that has no foreign key to its parent (the sandbox has such leftovers in sales_order_grid).
SELECT GREATEST(v, (SELECT COALESCE(MAX(entity_id), 0) + 1 FROM customer_grid_flat)) INTO @c0
FROM perf_seed_state WHERE k = 'ai:customer_entity';
SELECT v INTO @a0 FROM perf_seed_state WHERE k = 'ai:customer_address_entity';
SELECT v INTO @cat0 FROM perf_seed_state WHERE k = 'ai:catalog_category_entity';
SELECT GREATEST(v, (SELECT COALESCE(MAX(product_id), 0) + 1 FROM cataloginventory_stock_status)) INTO @p0
FROM perf_seed_state WHERE k = 'ai:catalog_product_entity';
SELECT GREATEST(v, (SELECT COALESCE(MAX(entity_id), 0) + 1 FROM sales_order_grid)) INTO @o0
FROM perf_seed_state WHERE k = 'ai:sales_order';
SELECT v INTO @oa0 FROM perf_seed_state WHERE k = 'ai:sales_order_address';
SELECT v INTO @q0 FROM perf_seed_state WHERE k = 'ai:quote';
SELECT v INTO @m0 FROM perf_seed_state WHERE k = 'ai:ordo_message_log';
SELECT v INTO @s0 FROM perf_seed_state WHERE k = 'ai:ordo_segment';
SELECT v INTO @camp0 FROM perf_seed_state WHERE k = 'ai:ordo_campaign';

SELECT root_category_id INTO @root FROM store_group WHERE group_id = 1;
SELECT path, level, children_count INTO @root_path, @root_level, @root_children
FROM catalog_category_entity WHERE entity_id = @root;
INSERT INTO perf_seed_state (k, v) VALUES ('root_category_id', @root), ('root_children_count', @root_children);

SELECT entity_type_id, default_attribute_set_id INTO @et_cat, @set_cat FROM eav_entity_type WHERE entity_type_code = 'catalog_category';
SELECT entity_type_id, default_attribute_set_id INTO @et_prod, @set_prod FROM eav_entity_type WHERE entity_type_code = 'catalog_product';
SELECT attribute_id INTO @at_cat_name FROM eav_attribute WHERE entity_type_id = @et_cat AND attribute_code = 'name';
SELECT attribute_id INTO @at_cat_active FROM eav_attribute WHERE entity_type_id = @et_cat AND attribute_code = 'is_active';
SELECT attribute_id INTO @at_cat_menu FROM eav_attribute WHERE entity_type_id = @et_cat AND attribute_code = 'include_in_menu';
SELECT attribute_id INTO @at_cat_anchor FROM eav_attribute WHERE entity_type_id = @et_cat AND attribute_code = 'is_anchor';
SELECT attribute_id INTO @at_name FROM eav_attribute WHERE entity_type_id = @et_prod AND attribute_code = 'name';
SELECT attribute_id INTO @at_price FROM eav_attribute WHERE entity_type_id = @et_prod AND attribute_code = 'price';
SELECT attribute_id INTO @at_weight FROM eav_attribute WHERE entity_type_id = @et_prod AND attribute_code = 'weight';
SELECT attribute_id INTO @at_status FROM eav_attribute WHERE entity_type_id = @et_prod AND attribute_code = 'status';
SELECT attribute_id INTO @at_visibility FROM eav_attribute WHERE entity_type_id = @et_prod AND attribute_code = 'visibility';
SELECT attribute_id INTO @at_tax FROM eav_attribute WHERE entity_type_id = @et_prod AND attribute_code = 'tax_class_id';

-- Numbers table 1..@n_max.
CREATE TABLE perf_tmp_seq (n INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE = InnoDB;
SET SESSION cte_max_recursion_depth = 10000;
INSERT INTO perf_tmp_seq (n)
WITH RECURSIVE k (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM k WHERE n < 10000)
SELECT (b.n - 1) * 10000 + a.n FROM k a JOIN k b ON b.n <= CEIL(@n_max / 10000);

-- ---------------------------------------------------------------------------------------------
-- Customers: 70% buyers (the first @n_buy), 2% B2B (Wholesale group, the heaviest buyers),
-- every 20th on the second website, one default address each.
-- ---------------------------------------------------------------------------------------------
CREATE TABLE perf_tmp_customer (
    n INT UNSIGNED NOT NULL PRIMARY KEY,
    id INT UNSIGNED NOT NULL,
    address_id INT UNSIGNED NOT NULL,
    website_id SMALLINT UNSIGNED NOT NULL,
    store_id SMALLINT UNSIGNED NOT NULL,
    group_id SMALLINT UNSIGNED NOT NULL,
    firstname VARCHAR(32) NOT NULL,
    lastname VARCHAR(32) NOT NULL,
    email VARCHAR(64) NOT NULL,
    company VARCHAR(64) NULL,
    country CHAR(2) NOT NULL,
    city VARCHAR(32) NOT NULL,
    postcode VARCHAR(10) NOT NULL,
    street VARCHAR(64) NOT NULL,
    telephone VARCHAR(20) NOT NULL,
    created_at DATETIME NOT NULL,
    dob DATE NOT NULL,
    gender TINYINT UNSIGNED NOT NULL
) ENGINE = InnoDB;

INSERT INTO perf_tmp_customer
SELECT n,
       @c0 + n - 1,
       @a0 + n - 1,
       IF(n % 20 = 0, 2, 1),
       IF(n % 20 = 0, 2, 1),
       CASE WHEN n <= @n_b2b THEN 2 WHEN n % 7 = 0 THEN 3 ELSE 1 END,
       ELT(1 + n % 12, 'Anna', 'Piotr', 'Maria', 'Jan', 'Laura', 'Tomas', 'Emma', 'Lukas', 'Sofia', 'Noah', 'Julia', 'Adam'),
       ELT(1 + FLOOR(n / 12) % 12, 'Nowak', 'Schmidt', 'Smith', 'Martin', 'Kowalski', 'Muller', 'Brown', 'Bernard', 'Wisniewski', 'Weber', 'Taylor', 'Dubois'),
       CONCAT('perf-', n, '@perf.seed'),
       IF(n <= @n_b2b, CONCAT('PERF Wholesale ', n), NULL),
       ELT(1 + CRC32(CONCAT('cty', n)) % 20, 'PL', 'PL', 'PL', 'PL', 'PL', 'PL', 'DE', 'DE', 'DE', 'DE', 'US', 'US', 'US', 'FR', 'FR', 'GB', 'GB', 'NL', 'CZ', 'IT'),
       CONCAT('City ', n % 500),
       LPAD(CRC32(CONCAT('pc', n)) % 100000, 5, '0'),
       CONCAT(1 + n % 200, ' Perf Street'),
       CONCAT('+48', LPAD(n, 9, '0')),
       IF(n <= @n_buy,
          NOW() - INTERVAL (1095 + CRC32(CONCAT('ca', n)) % 200) DAY,
          NOW() - INTERVAL (CRC32(CONCAT('ca', n)) % 1200) DAY) - INTERVAL (CRC32(CONCAT('cs', n)) % 86400) SECOND,
       DATE('1950-01-01') + INTERVAL (CRC32(CONCAT('dob', n)) % 18000) DAY,
       1 + n % 2
FROM perf_tmp_seq WHERE n <= @n_cust;

INSERT INTO customer_entity (entity_id, website_id, email, group_id, store_id, created_at, updated_at, is_active,
                             disable_auto_group_change, created_in, firstname, lastname, dob, gender,
                             default_billing, default_shipping, failures_num)
SELECT id, website_id, email, group_id, store_id, created_at, created_at, 1,
       0, IF(store_id = 2, 'QA Second View', 'Default Store View'), firstname, lastname, dob, gender,
       address_id, address_id, 0
FROM perf_tmp_customer;

INSERT INTO customer_address_entity (entity_id, parent_id, created_at, updated_at, is_active, city, company, country_id,
                                     firstname, lastname, postcode, street, telephone)
SELECT address_id, id, created_at, created_at, 1, city, company, country, firstname, lastname, postcode, street, telephone
FROM perf_tmp_customer;

INSERT INTO customer_grid_flat (entity_id, name, email, group_id, created_at, website_id, created_in, dob, gender,
                                shipping_full, billing_full, billing_firstname, billing_lastname, billing_telephone,
                                billing_postcode, billing_country_id, billing_street, billing_city, billing_company)
SELECT id, CONCAT(firstname, ' ', lastname), email, group_id, created_at, website_id,
       IF(store_id = 2, 'QA Second View', 'Default Store View'), dob, gender,
       CONCAT(street, ' ', city, ' ', postcode), CONCAT(street, ' ', city, ' ', postcode),
       firstname, lastname, telephone, postcode, country, street, city, company
FROM perf_tmp_customer;

-- ---------------------------------------------------------------------------------------------
-- Categories: 20 top-level under the default root, 9 children each (200 in total).
-- ---------------------------------------------------------------------------------------------
CREATE TABLE perf_tmp_category (
    n INT UNSIGNED NOT NULL PRIMARY KEY,
    id INT UNSIGNED NOT NULL,
    parent_id INT UNSIGNED NOT NULL,
    path VARCHAR(255) NOT NULL,
    level INT NOT NULL,
    position INT NOT NULL,
    children_count INT NOT NULL
) ENGINE = InnoDB;

INSERT INTO perf_tmp_category
SELECT n, @cat0 + n - 1, @root, CONCAT(@root_path, '/', @cat0 + n - 1), @root_level + 1, 100 + n, 9
FROM perf_tmp_seq WHERE n <= 20;

INSERT INTO perf_tmp_category
SELECT n, @cat0 + n - 1, @cat0 + FLOOR((n - 21) / 9),
       CONCAT(@root_path, '/', @cat0 + FLOOR((n - 21) / 9), '/', @cat0 + n - 1),
       @root_level + 2, 1 + (n - 21) % 9, 0
FROM perf_tmp_seq WHERE n BETWEEN 21 AND 200;

INSERT INTO catalog_category_entity (entity_id, attribute_set_id, parent_id, created_at, updated_at, path, position, level, children_count)
SELECT id, @set_cat, parent_id, NOW(), NOW(), path, position, level, children_count FROM perf_tmp_category;

INSERT INTO catalog_category_entity_varchar (attribute_id, store_id, entity_id, value)
SELECT @at_cat_name, 0, id, CONCAT('PERF Category ', n) FROM perf_tmp_category;

INSERT INTO catalog_category_entity_int (attribute_id, store_id, entity_id, value)
SELECT a.attribute_id, 0, c.id, 1
FROM perf_tmp_category c
JOIN (SELECT @at_cat_active AS attribute_id UNION ALL SELECT @at_cat_menu UNION ALL SELECT @at_cat_anchor) a;

UPDATE catalog_category_entity SET children_count = children_count + 200 WHERE entity_id = @root;

-- ---------------------------------------------------------------------------------------------
-- Products: simple, enabled (every 50th disabled), visible, in stock (every 25th out of stock),
-- in one leaf category and its parent, every 4th also on the second website.
-- Price of product n is a pure function of n so order/quote lines need no join.
-- ---------------------------------------------------------------------------------------------
INSERT INTO catalog_product_entity (entity_id, attribute_set_id, type_id, sku, has_options, required_options, created_at, updated_at)
SELECT @p0 + n - 1, @set_prod, 'simple', CONCAT('PERF-', LPAD(n, 6, '0')), 0, 0,
       NOW() - INTERVAL (1200 - n % 1200) DAY, NOW()
FROM perf_tmp_seq WHERE n <= @n_prod;

INSERT INTO catalog_product_entity_varchar (attribute_id, store_id, entity_id, value)
SELECT @at_name, 0, @p0 + n - 1, CONCAT('PERF Product ', n) FROM perf_tmp_seq WHERE n <= @n_prod;

INSERT INTO catalog_product_entity_decimal (attribute_id, store_id, entity_id, value)
SELECT @at_price, 0, @p0 + n - 1, ROUND(4.99 + 495 * POW(((n * 7919) % 10007) / 10007, 3), 2) FROM perf_tmp_seq WHERE n <= @n_prod
UNION ALL
SELECT @at_weight, 0, @p0 + n - 1, 1 FROM perf_tmp_seq WHERE n <= @n_prod;

INSERT INTO catalog_product_entity_int (attribute_id, store_id, entity_id, value)
SELECT @at_status, 0, @p0 + n - 1, IF(n % 50 = 0, 2, 1) FROM perf_tmp_seq WHERE n <= @n_prod
UNION ALL
SELECT @at_visibility, 0, @p0 + n - 1, 4 FROM perf_tmp_seq WHERE n <= @n_prod
UNION ALL
SELECT @at_tax, 0, @p0 + n - 1, 2 FROM perf_tmp_seq WHERE n <= @n_prod;

INSERT INTO catalog_product_website (product_id, website_id)
SELECT @p0 + n - 1, 1 FROM perf_tmp_seq WHERE n <= @n_prod
UNION ALL
SELECT @p0 + n - 1, 2 FROM perf_tmp_seq WHERE n <= @n_prod AND n % 4 = 0;

INSERT INTO cataloginventory_stock_item (product_id, stock_id, qty, is_in_stock, website_id)
SELECT @p0 + n - 1, 1, IF(n % 25 = 0, 0, 1 + CRC32(CONCAT('qty', n)) % 500), IF(n % 25 = 0, 0, 1), 0
FROM perf_tmp_seq WHERE n <= @n_prod;

INSERT INTO cataloginventory_stock_status (product_id, website_id, stock_id, qty, stock_status)
SELECT @p0 + n - 1, 0, 1, IF(n % 25 = 0, 0, 1 + CRC32(CONCAT('qty', n)) % 500), IF(n % 25 = 0, 0, 1)
FROM perf_tmp_seq WHERE n <= @n_prod;

INSERT INTO catalog_category_product (category_id, product_id, position)
SELECT @cat0 + 20 + (n - 1) % 180, @p0 + n - 1, 0 FROM perf_tmp_seq WHERE n <= @n_prod
UNION ALL
SELECT @cat0 + FLOOR(((n - 1) % 180) / 9), @p0 + n - 1, 0 FROM perf_tmp_seq WHERE n <= @n_prod;

-- ---------------------------------------------------------------------------------------------
-- Orders over the last 3 years (more recent ones more frequent): 10% guests, 15% of the rest
-- spread evenly over all buyers (many one- and two-order customers), 85% concentrated on the
-- top 10% (B2B accounts with hundreds of orders). 8% canceled, 3% closed (refunded), 4%
-- processing, 2% pending, the rest complete. 1-5 lines per order, B2B lines with large qty.
-- ---------------------------------------------------------------------------------------------
CREATE TABLE perf_tmp_order (
    n INT UNSIGNED NOT NULL PRIMARY KEY,
    id INT UNSIGNED NOT NULL,
    cust_n INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    state VARCHAR(16) NOT NULL,
    n_items TINYINT UNSIGNED NOT NULL,
    store_id SMALLINT UNSIGNED NOT NULL,
    b2b TINYINT UNSIGNED NOT NULL
) ENGINE = InnoDB;

INSERT INTO perf_tmp_order
SELECT x.n, @o0 + x.n - 1, x.cust_n, x.created_at, x.state, x.n_items,
       IF(x.cust_n IS NOT NULL AND x.cust_n % 20 = 0, 2, 1),
       IF(x.cust_n IS NOT NULL AND x.cust_n <= @n_b2b, 1, 0)
FROM (
    SELECT n,
           CASE
               WHEN CRC32(CONCAT('g', n)) % 100 < 10 THEN NULL
               WHEN CRC32(CONCAT('m', n)) % 100 < 15 THEN 1 + FLOOR(@n_buy * CRC32(CONCAT('c', n)) / 4294967296)
               ELSE 1 + FLOOR(@n_loyal * POW(CRC32(CONCAT('c', n)) / 4294967296, 1.6))
           END AS cust_n,
           NOW() - INTERVAL FLOOR(1095 * POW(CRC32(CONCAT('d', n)) / 4294967296, 1.3)) DAY
                 - INTERVAL (CRC32(CONCAT('t', n)) % 86400) SECOND AS created_at,
           CASE
               WHEN CRC32(CONCAT('s', n)) % 100 < 8 THEN 'canceled'
               WHEN CRC32(CONCAT('s', n)) % 100 < 11 THEN 'closed'
               WHEN CRC32(CONCAT('s', n)) % 100 < 15 THEN 'processing'
               WHEN CRC32(CONCAT('s', n)) % 100 < 17 THEN 'new'
               ELSE 'complete'
           END AS state,
           1 + CRC32(CONCAT('i', n)) % 5 AS n_items
    FROM perf_tmp_seq WHERE n <= @n_ord
) x;

INSERT INTO sales_order_item (order_id, store_id, created_at, updated_at, product_id, product_type, sku, name, weight,
                              is_virtual, is_qty_decimal, no_discount, qty_ordered, qty_invoiced, qty_shipped,
                              qty_canceled, qty_refunded, price, base_price, original_price, base_original_price,
                              row_total, base_row_total, row_invoiced, base_row_invoiced, price_incl_tax,
                              base_price_incl_tax, row_total_incl_tax, base_row_total_incl_tax, tax_amount,
                              base_tax_amount, tax_percent, discount_amount, base_discount_amount, row_weight)
SELECT l.order_id, l.store_id, l.created_at, l.created_at, @p0 + l.prod_n - 1, 'simple', CONCAT('PERF-', LPAD(l.prod_n, 6, '0')),
       CONCAT('PERF Product ', l.prod_n), 1, 0, 0, 0, l.qty,
       IF(l.state IN ('complete', 'closed', 'processing'), l.qty, 0),
       IF(l.state IN ('complete', 'closed'), l.qty, 0),
       IF(l.state = 'canceled', l.qty, 0),
       IF(l.state = 'closed', l.qty, 0),
       l.price, l.price, l.price, l.price,
       l.price * l.qty, l.price * l.qty,
       IF(l.state IN ('complete', 'closed', 'processing'), l.price * l.qty, 0),
       IF(l.state IN ('complete', 'closed', 'processing'), l.price * l.qty, 0),
       l.price, l.price, l.price * l.qty, l.price * l.qty, 0, 0, 0, 0, 0, l.qty
FROM (
    SELECT p.*, ROUND(4.99 + 495 * POW(((p.prod_n * 7919) % 10007) / 10007, 3), 2) AS price
    FROM (
        SELECT o.id AS order_id, o.store_id, o.created_at, o.state,
               1 + FLOOR(@n_prod * POW(CRC32(CONCAT('p', o.n, '-', s.n)) / 4294967296, 1.8)) AS prod_n,
               IF(o.b2b = 1, 2 + CRC32(CONCAT('q', o.n, '-', s.n)) % 10, 1 + CRC32(CONCAT('q', o.n, '-', s.n)) % 3) AS qty
        FROM perf_tmp_order o
        JOIN perf_tmp_seq s ON s.n <= o.n_items
    ) p
) l;

CREATE TABLE perf_tmp_order_total (
    order_id INT UNSIGNED NOT NULL PRIMARY KEY,
    subtotal DECIMAL(20, 4) NOT NULL,
    qty DECIMAL(12, 4) NOT NULL
) ENGINE = InnoDB;

INSERT INTO perf_tmp_order_total
SELECT order_id, SUM(row_total), SUM(qty_ordered)
FROM sales_order_item
WHERE order_id BETWEEN @o0 AND @o0 + @n_ord - 1
GROUP BY order_id;

INSERT INTO sales_order (entity_id, state, status, increment_id, protect_code, shipping_description, is_virtual, store_id,
                         store_name, customer_id, customer_email, customer_firstname, customer_lastname,
                         customer_group_id, customer_is_guest, customer_note_notify, email_sent, send_email,
                         base_currency_code, global_currency_code, order_currency_code, store_currency_code,
                         base_to_global_rate, base_to_order_rate, store_to_base_rate, store_to_order_rate,
                         subtotal, base_subtotal, shipping_amount, base_shipping_amount, tax_amount, base_tax_amount,
                         discount_amount, base_discount_amount, grand_total, base_grand_total,
                         total_qty_ordered, base_total_qty_ordered, total_item_count, weight,
                         total_invoiced, base_total_invoiced, total_paid, base_total_paid,
                         subtotal_invoiced, base_subtotal_invoiced,
                         total_canceled, base_total_canceled, subtotal_canceled, base_subtotal_canceled,
                         total_refunded, base_total_refunded, subtotal_refunded, base_subtotal_refunded,
                         total_offline_refunded, base_total_offline_refunded,
                         billing_address_id, remote_ip, created_at, updated_at)
SELECT o.id, o.state, IF(o.state = 'new', 'pending', o.state), CONCAT('PERF-', LPAD(o.n, 9, '0')),
       SUBSTRING(MD5(CONCAT('perf', o.n)), 1, 12), 'Flat Rate - Fixed', 0, o.store_id,
       IF(o.store_id = 2, 'QA Second Website\nQA Second Store\nQA Second View', 'Main Website\nMain Website Store\nDefault Store View'),
       c.id, COALESCE(c.email, CONCAT('perf-guest-o', o.n, '@perf.seed')), COALESCE(c.firstname, 'Guest'),
       COALESCE(c.lastname, CONCAT('Buyer ', o.n)), COALESCE(c.group_id, 0), IF(c.id IS NULL, 1, 0), 0, 1, 1,
       'USD', 'USD', 'USD', 'USD', 1, 1, 0, 0,
       t.subtotal, t.subtotal, 5, 5, 0, 0, 0, 0, t.subtotal + 5, t.subtotal + 5,
       t.qty, t.qty, o.n_items, t.qty,
       IF(o.state IN ('complete', 'closed', 'processing'), t.subtotal + 5, NULL),
       IF(o.state IN ('complete', 'closed', 'processing'), t.subtotal + 5, NULL),
       IF(o.state IN ('complete', 'closed', 'processing'), t.subtotal + 5, NULL),
       IF(o.state IN ('complete', 'closed', 'processing'), t.subtotal + 5, NULL),
       IF(o.state IN ('complete', 'closed', 'processing'), t.subtotal, NULL),
       IF(o.state IN ('complete', 'closed', 'processing'), t.subtotal, NULL),
       IF(o.state = 'canceled', t.subtotal + 5, NULL), IF(o.state = 'canceled', t.subtotal + 5, NULL),
       IF(o.state = 'canceled', t.subtotal, NULL), IF(o.state = 'canceled', t.subtotal, NULL),
       IF(o.state = 'closed', t.subtotal + 5, NULL), IF(o.state = 'closed', t.subtotal + 5, NULL),
       IF(o.state = 'closed', t.subtotal, NULL), IF(o.state = 'closed', t.subtotal, NULL),
       IF(o.state = 'closed', t.subtotal + 5, NULL), IF(o.state = 'closed', t.subtotal + 5, NULL),
       @oa0 + o.n - 1, '127.0.0.1', o.created_at, o.created_at
FROM perf_tmp_order o
JOIN perf_tmp_order_total t ON t.order_id = o.id
LEFT JOIN perf_tmp_customer c ON c.n = o.cust_n;

INSERT INTO sales_order_address (entity_id, parent_id, customer_address_id, customer_id, address_type, email, firstname,
                                 lastname, company, street, city, postcode, country_id, telephone)
SELECT @oa0 + o.n - 1, o.id, c.address_id, c.id, 'billing',
       COALESCE(c.email, CONCAT('perf-guest-o', o.n, '@perf.seed')), COALESCE(c.firstname, 'Guest'),
       COALESCE(c.lastname, CONCAT('Buyer ', o.n)), c.company,
       COALESCE(c.street, CONCAT(1 + o.n % 200, ' Guest Street')), COALESCE(c.city, CONCAT('City ', o.n % 500)),
       COALESCE(c.postcode, LPAD(o.n % 100000, 5, '0')),
       COALESCE(c.country, ELT(1 + CRC32(CONCAT('gc', o.n)) % 5, 'PL', 'PL', 'DE', 'US', 'GB')),
       COALESCE(c.telephone, '+48000000000')
FROM perf_tmp_order o
LEFT JOIN perf_tmp_customer c ON c.n = o.cust_n;

INSERT INTO sales_order_payment (parent_id, method, amount_ordered, base_amount_ordered, amount_paid, base_amount_paid,
                                 shipping_amount, base_shipping_amount, additional_information)
SELECT so.entity_id, 'checkmo', so.grand_total, so.base_grand_total, so.total_paid, so.base_total_paid, 5, 5,
       '{"method_title":"Check \\/ Money order"}'
FROM sales_order so
WHERE so.entity_id BETWEEN @o0 AND @o0 + @n_ord - 1;

INSERT INTO sales_order_grid (entity_id, status, store_id, store_name, customer_id, base_grand_total, base_total_paid,
                              grand_total, total_paid, increment_id, base_currency_code, order_currency_code,
                              shipping_name, billing_name, created_at, updated_at, billing_address, shipping_address,
                              shipping_information, customer_email, customer_group, subtotal, shipping_and_handling,
                              customer_name, payment_method, total_refunded)
SELECT so.entity_id, so.status, so.store_id, so.store_name, so.customer_id, so.base_grand_total, so.base_total_paid,
       so.grand_total, so.total_paid, so.increment_id, 'USD', 'USD',
       CONCAT(a.firstname, ' ', a.lastname), CONCAT(a.firstname, ' ', a.lastname), so.created_at, so.updated_at,
       CONCAT(a.street, ',', a.city, ',', a.postcode), CONCAT(a.street, ',', a.city, ',', a.postcode),
       'Flat Rate - Fixed', so.customer_email, so.customer_group_id, so.subtotal, 5,
       CONCAT(so.customer_firstname, ' ', so.customer_lastname), 'checkmo', so.total_refunded
FROM sales_order so
JOIN sales_order_address a ON a.entity_id = so.billing_address_id
WHERE so.entity_id BETWEEN @o0 AND @o0 + @n_ord - 1;

-- ---------------------------------------------------------------------------------------------
-- Quotes (abandoned carts): the first @n_qc belong to distinct customers, the rest are guests
-- (a third of them without an email). 75% active, last touched within 180 days with a strong
-- bias to recent (about 1 in 8 within the last 24 hours); 1-4 lines each.
-- ---------------------------------------------------------------------------------------------
CREATE TABLE perf_tmp_quote (
    n INT UNSIGNED NOT NULL PRIMARY KEY,
    id INT UNSIGNED NOT NULL,
    cust_n INT UNSIGNED NULL,
    is_active TINYINT UNSIGNED NOT NULL,
    updated_at DATETIME NOT NULL,
    n_items TINYINT UNSIGNED NOT NULL
) ENGINE = InnoDB;

INSERT INTO perf_tmp_quote
SELECT n, @q0 + n - 1,
       IF(n <= @n_qc, 1 + (n * 7919) % @n_cust, NULL),
       IF(CRC32(CONCAT('qa', n)) % 100 < 75, 1, 0),
       NOW() - INTERVAL FLOOR(259200 * POW(CRC32(CONCAT('qu', n)) / 4294967296, 2.5)) MINUTE,
       1 + CRC32(CONCAT('qi', n)) % 4
FROM perf_tmp_seq WHERE n <= @n_quote;

INSERT INTO quote_item (quote_id, created_at, updated_at, product_id, store_id, is_virtual, sku, name, is_qty_decimal,
                        no_discount, weight, qty, price, base_price, row_total, base_row_total, row_weight,
                        product_type, price_incl_tax, base_price_incl_tax, row_total_incl_tax, base_row_total_incl_tax)
SELECT l.quote_id, l.updated_at, l.updated_at, @p0 + l.prod_n - 1, 1, 0, CONCAT('PERF-', LPAD(l.prod_n, 6, '0')),
       CONCAT('PERF Product ', l.prod_n), 0, 0, 1, l.qty, l.price, l.price, l.price * l.qty, l.price * l.qty, l.qty,
       'simple', l.price, l.price, l.price * l.qty, l.price * l.qty
FROM (
    SELECT p.*, ROUND(4.99 + 495 * POW(((p.prod_n * 7919) % 10007) / 10007, 3), 2) AS price
    FROM (
        SELECT q.id AS quote_id, q.updated_at,
               1 + FLOOR(@n_prod * POW(CRC32(CONCAT('qp', q.n, '-', s.n)) / 4294967296, 1.8)) AS prod_n,
               1 + CRC32(CONCAT('qq', q.n, '-', s.n)) % 3 AS qty
        FROM perf_tmp_quote q
        JOIN perf_tmp_seq s ON s.n <= q.n_items
    ) p
) l;

INSERT INTO quote (entity_id, store_id, created_at, updated_at, is_active, is_virtual, is_multi_shipping, items_count,
                   items_qty, orig_order_id, store_to_base_rate, store_to_quote_rate, base_currency_code,
                   store_currency_code, quote_currency_code, global_currency_code, base_to_global_rate,
                   base_to_quote_rate, grand_total, base_grand_total, subtotal, base_subtotal, subtotal_with_discount,
                   base_subtotal_with_discount, checkout_method, customer_id, customer_tax_class_id, customer_group_id,
                   customer_email, customer_firstname, customer_lastname, customer_is_guest, customer_note, remote_ip,
                   is_changed, trigger_recollect, is_persistent)
SELECT q.id, 1, q.updated_at - INTERVAL (CRC32(CONCAT('qc', q.n)) % 72) HOUR, q.updated_at, q.is_active, 0, 0,
       t.cnt, t.qty, 0, 0, 0, 'USD', 'USD', 'USD', 'USD', 1, 1, t.subtotal, t.subtotal, t.subtotal, t.subtotal,
       t.subtotal, t.subtotal, IF(c.id IS NULL, 'guest', NULL), c.id, 3, COALESCE(c.group_id, 0),
       IF(c.id IS NULL, IF(q.n % 3 = 0, NULL, CONCAT('perf-guest-q', q.n, '@perf.seed')), c.email),
       c.firstname, c.lastname, IF(c.id IS NULL, 1, 0), 'PERF-SEED', '127.0.0.1', 0, 0, 0
FROM perf_tmp_quote q
JOIN (
    SELECT quote_id, COUNT(*) AS cnt, SUM(qty) AS qty, SUM(row_total) AS subtotal
    FROM quote_item
    WHERE quote_id BETWEEN @q0 AND @q0 + @n_quote - 1
    GROUP BY quote_id
) t ON t.quote_id = q.id
LEFT JOIN perf_tmp_customer c ON c.n = q.cust_n;

-- ---------------------------------------------------------------------------------------------
-- Storefront traffic: the last 7 days (the default raw-event retention PruneVisitorEvents keeps),
-- about 5 events per visitor, a quarter of visitors stitched to a seeded customer. Product
-- views / cart adds favour popular SKUs.
-- ---------------------------------------------------------------------------------------------
INSERT INTO ordo_visitor_event (visitor_id, customer_id, event_type, event_key, created_at)
SELECT CONCAT('perf-v', x.v),
       IF(x.v % 4 = 0, @c0 + (x.v * 31) % @n_cust, NULL),
       CASE
           WHEN x.e < 45 THEN 'page_view'
           WHEN x.e < 80 THEN 'product_view'
           WHEN x.e < 88 THEN 'category_view'
           WHEN x.e < 94 THEN 'cart_add'
           WHEN x.e < 96 THEN 'checkout_start'
           WHEN x.e < 99 THEN 'element_clicked'
           ELSE 'search_no_results'
       END,
       CASE
           WHEN x.e < 45 THEN NULL
           WHEN x.e < 80 THEN CONCAT('PERF-', LPAD(x.prod_n, 6, '0'))
           WHEN x.e < 88 THEN CAST(@cat0 + x.n % 200 AS CHAR)
           WHEN x.e < 94 THEN CONCAT('PERF-', LPAD(x.prod_n, 6, '0'))
           WHEN x.e < 96 THEN NULL
           WHEN x.e < 99 THEN 'perf-cta'
           ELSE CONCAT('perf query ', x.n % 50)
       END,
       NOW() - INTERVAL (CRC32(CONCAT('vt', x.n)) % 604800) SECOND
FROM (
    SELECT n,
           1 + FLOOR(@n_vis * POW(CRC32(CONCAT('v', n)) / 4294967296, 1.3)) AS v,
           CRC32(CONCAT('e', n)) % 100 AS e,
           1 + FLOOR(@n_prod * POW(CRC32(CONCAT('vp', n)) / 4294967296, 1.8)) AS prod_n
    FROM perf_tmp_seq WHERE n <= @n_ve
) x;

-- ---------------------------------------------------------------------------------------------
-- Campaigns (disabled, so they never fire), message log over the last year, opens/clicks.
-- ---------------------------------------------------------------------------------------------
INSERT INTO ordo_campaign (entity_id, name, trigger_event, enabled, condition_logic, holdout_percent)
SELECT @camp0 + n - 1, CONCAT('PERF Campaign ', n), 'order_placed', 0, 'all', 0 FROM perf_tmp_seq WHERE n <= 5;

INSERT INTO ordo_message_log (entity_id, channel, customer_id, to_address, provider_message_id, status, error_code,
                              sent_at, updated_at, campaign_id, variant)
SELECT @m0 + x.n - 1, x.channel, @c0 + x.cn - 1,
       IF(x.channel = 'email', CONCAT('perf-', x.cn, '@perf.seed'), CONCAT('+48', LPAD(x.cn, 9, '0'))),
       CONCAT('PERF-', x.n), x.status, IF(x.status = 'failed', 'E500', NULL), x.sent_at, x.sent_at,
       IF(x.camp < 80, @camp0 + x.camp % 5, NULL), IF(x.camp < 80, ELT(1 + x.n % 2, 'A', 'B'), NULL)
FROM (
    SELECT n,
           IF(CRC32(CONCAT('ch', n)) % 100 < 88, 'email', 'sms') AS channel,
           1 + CRC32(CONCAT('mc', n)) % @n_cust AS cn,
           CASE
               WHEN CRC32(CONCAT('ms', n)) % 100 < 60 THEN 'delivered'
               WHEN CRC32(CONCAT('ms', n)) % 100 < 85 THEN 'sent'
               WHEN CRC32(CONCAT('ms', n)) % 100 < 93 THEN 'failed'
               WHEN CRC32(CONCAT('ms', n)) % 100 < 97 THEN 'opted_out'
               ELSE 'suppressed'
           END AS status,
           NOW() - INTERVAL (CRC32(CONCAT('mt', n)) % 31536000) SECOND AS sent_at,
           CRC32(CONCAT('mk', n)) % 100 AS camp
    FROM perf_tmp_seq WHERE n <= @n_msg
) x;

INSERT INTO ordo_message_log_event (message_log_id, event_type, url, created_at)
SELECT entity_id, 'opened', NULL, sent_at + INTERVAL (CRC32(CONCAT('oo', entity_id)) % 86400) SECOND
FROM ordo_message_log
WHERE entity_id BETWEEN @m0 AND @m0 + @n_msg - 1 AND channel = 'email' AND status IN ('sent', 'delivered')
  AND CRC32(CONCAT('oe', entity_id)) % 100 < 45
UNION ALL
SELECT entity_id, 'clicked', CONCAT('https://perf.seed/product/', entity_id % 1000),
       sent_at + INTERVAL (CRC32(CONCAT('ce', entity_id)) % 172800) SECOND
FROM ordo_message_log
WHERE entity_id BETWEEN @m0 AND @m0 + @n_msg - 1 AND channel = 'email' AND status IN ('sent', 'delivered')
  AND CRC32(CONCAT('oe', entity_id)) % 100 < 12;

-- ---------------------------------------------------------------------------------------------
-- Customer tags.
-- ---------------------------------------------------------------------------------------------
INSERT INTO ordo_customer_tag (customer_id, tag, added_at)
SELECT c.id, t.tag, NOW() - INTERVAL (CRC32(CONCAT(t.tag, c.n)) % 365) DAY
FROM perf_tmp_customer c
JOIN (
    SELECT 'vip' AS tag, 0 AS pct UNION ALL
    SELECT 'wholesale_buyer', 0 UNION ALL
    SELECT 'newsletter', 40 UNION ALL
    SELECT 'win_back_candidate', 15 UNION ALL
    SELECT 'loyal', 10
) t ON (t.pct = 0 AND c.n <= @n_b2b) OR (t.pct > 0 AND CRC32(CONCAT(t.tag, '-', c.n)) % 100 < t.pct);

-- ---------------------------------------------------------------------------------------------
-- Segments covering the common condition shapes (tag, RFM-style aggregates over orders,
-- category purchase, nested group with country + recency).
-- ---------------------------------------------------------------------------------------------
INSERT INTO ordo_segment (entity_id, name, enabled, customer_facing, condition_logic)
VALUES (@s0, 'PERF VIP', 1, 0, 'all'),
       (@s0 + 1, 'PERF Frequent buyers', 1, 0, 'all'),
       (@s0 + 2, 'PERF Big spenders', 1, 0, 'all'),
       (@s0 + 3, 'PERF Category buyers', 1, 0, 'all'),
       (@s0 + 4, 'PERF Recent PL or DE', 1, 0, 'all');

INSERT INTO ordo_segment_condition (segment_id, type, params, sort_order)
VALUES (@s0, 'tag', '{"tags":["vip"]}', 0),
       (@s0 + 1, 'order_frequency_at_least', '{"count":"5"}', 0),
       (@s0 + 2, 'monetary_total_at_least', '{"amount":"1000"}', 0),
       (@s0 + 3, 'purchased_category', CONCAT('{"category_id":"', @cat0, '"}'), 0),
       (@s0 + 4, 'group', '{"logic":"all","conditions":[{"type":"country_in","params":{"countries":"PL,DE"}},{"type":"recency_days_at_most","params":{"days":"90"}}]}', 0);

INSERT INTO ordo_segment_website (segment_id, website_id)
SELECT @s0 + n - 1, 1 FROM perf_tmp_seq WHERE n <= 5;

DROP TABLE perf_tmp_seq, perf_tmp_customer, perf_tmp_category, perf_tmp_order, perf_tmp_order_total, perf_tmp_quote;
