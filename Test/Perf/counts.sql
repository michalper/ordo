-- Row count and AUTO_INCREMENT of every table the seed (or cleanup) can touch: the core tables in
-- @perf_tables (set by perf-seed.sh), every ordo_* table and the indexer changelog (*_cl)
-- tables. Diff the output taken before seed.sql with the output taken after cleanup.sql - it
-- must be identical.
SET SESSION information_schema_stats_expiry = 0;
SET SESSION group_concat_max_len = 1000000;

SET @q = (
    SELECT GROUP_CONCAT(
               CONCAT('SELECT ''', table_name, ''' AS tbl, COUNT(*) AS cnt, ',
                      COALESCE(auto_increment, 'NULL'), ' AS auto_inc FROM `', table_name, '`')
               ORDER BY table_name SEPARATOR ' UNION ALL ')
    FROM information_schema.tables
    WHERE table_schema = DATABASE()
      AND table_type = 'BASE TABLE'
      AND (FIND_IN_SET(table_name, @perf_tables) > 0 OR table_name LIKE 'ordo\_%' OR table_name LIKE '%\_cl')
);
PREPARE perf_counts FROM @q;
EXECUTE perf_counts;
DEALLOCATE PREPARE perf_counts;
