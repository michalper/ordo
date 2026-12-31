#!/bin/bash
# The image has no cron service, and Ordo does its work in the store's scheduled jobs.
cd /data || exit 1
while true; do
  php bin/magento cron:run
  sleep 60
done
