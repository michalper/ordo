- `bin/magento setup:db:status` no longer asks for `setup:upgrade` right after an install or upgrade. The descriptions of
  73 Ordo tables and columns contained a character that MySQL removes, so they never matched. No data changes.
