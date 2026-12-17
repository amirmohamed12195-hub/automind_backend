#!/usr/bin/env sh
set -eu
cd "$(dirname "$0")/.."
php_bin="${AUTOMIND_PHP_BINARY:-/usr/bin/php}"
exec 9>storage/framework/billing-worker.lock
flock -n 9 || exit 0
"$php_bin" artisan automind:billing-sweep --no-interaction || echo "Billing sweep failed" >&2
exec "$php_bin" artisan queue:work database --queue=billing --stop-when-empty --max-time=45 --timeout=180 --tries=4 --sleep=1 --quiet
