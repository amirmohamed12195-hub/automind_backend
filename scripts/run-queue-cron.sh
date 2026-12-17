#!/usr/bin/env sh

set -eu

AUTOMIND_PROJECT_ROOT="$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)"
AUTOMIND_PHP_BINARY="${AUTOMIND_PHP_BINARY:-/usr/bin/php}"

cd "$AUTOMIND_PROJECT_ROOT"

"$AUTOMIND_PHP_BINARY" artisan automind:retention-review --no-interaction || echo "AutoMind retention review dispatch failed" >&2

sh scripts/run-billing-cron.sh >>storage/logs/billing-worker.log 2>&1 &

exec "$AUTOMIND_PHP_BINARY" artisan queue:work database \
    --queue=media-processing,diagnostic-ai,price-search,notifications,maintenance-reminders,default \
    --sleep=1 \
    --tries=4 \
    --timeout=240 \
    --max-time=55
