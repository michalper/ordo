#!/bin/bash
# Runs once, inside the container, when the demo store starts for the first time.
set -euo pipefail
cd /data

step() { echo "[ordo-demo] $(date +%T) $*"; }

step "Installing Ordo"
composer require "michalper/ordo${ORDO_VERSION:+:$ORDO_VERSION}" --no-interaction --no-progress --quiet
php bin/magento module:enable Ordo_Automation > /dev/null
php bin/magento setup:upgrade > /dev/null

step "Settings"
# Every email goes to the mailbox at http://localhost:8091, nothing leaves the computer.
# Abandoned carts are checked every minute instead of every 30, so there is less to wait for.
mysql -u root magento <<'SQL'
INSERT INTO core_config_data (scope, scope_id, path, value) VALUES
  ('default', 0, 'system/smtp/transport', 'smtp'),
  ('default', 0, 'system/smtp/host', 'localhost'),
  ('default', 0, 'system/smtp/port', '1025'),
  ('default', 0, 'design/header/welcome', 'Ordo demo store'),
  ('default', 0, 'admin/security/session_lifetime', '86400'),
  ('default', 0, 'general/store_information/name', 'Ordo Demo Store'),
  ('default', 0, 'ordo_automation/reorder/enabled', '1'),
  ('default', 0, 'ordo_automation/abandoned_cart/enabled', '1'),
  ('default', 0, 'ordo_automation/abandoned_cart/delay_minutes', '2'),
  ('default', 0, 'crontab/ordo/jobs/ordo_automation_send_abandoned_cart_reminders/schedule/cron_expr', '* * * * *')
ON DUPLICATE KEY UPDATE value = VALUES(value);
SQL
php bin/magento cache:flush > /dev/null

step "Products, customers and orders"
php /demo/data.php catalog
php bin/magento indexer:reindex > /dev/null
php /demo/data.php orders

step "Campaigns"
php /demo/data.php campaigns
php /demo/data.php reports
php bin/magento indexer:reindex > /dev/null
php bin/magento cache:flush > /dev/null
curl -s -o /dev/null -X DELETE http://localhost:8025/api/v1/messages

step "First page load"
curl -s -o /dev/null --max-time 120 http://localhost/ || true
curl -s -o /dev/null --max-time 120 http://localhost/admin || true
step "Ready: http://localhost:8090"
