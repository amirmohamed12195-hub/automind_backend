# Deployment

## Release sequence

1. Build an immutable PHP-FPM image from the repository and scan dependencies/image layers.
2. Inject production secrets at runtime. Run `php artisan automind:check-provider-config`; it makes no paid provider call.
3. Run `php artisan migrate --force` from one release task, create the public storage link, then run `php artisan db:seed --class=Database\\Seeders\\ReferenceDataSeeder --force`. The reference seeder is safe and idempotent; never enable demo seeding in production. Migrations are additive-first; delay destructive changes until old application versions are drained.
4. Warm configuration/routes/views, start web instances, and pass `/api/v1/health?type=readiness` before shifting traffic.
5. Start workers for all named queues and one scheduler leader. Restart workers after every deployment.
6. Run an authenticated smoke flow that does not invoke OpenAI, then an explicitly approved low-cost provider smoke if required.

## First production deployment

The host must provide PHP 8.3 with BCMath, Fileinfo, GD, Mbstring, OpenSSL,
PDO MySQL, Tokenizer, XML, and Zip extensions. Frontend assets are built before
release and committed for PHP-only shared hosts. Create the production
environment file and replace every `CHANGE_ME` value before continuing:

```bash
cp .env.production.example .env
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
php artisan key:generate --force
sh scripts/deploy-production.sh
```

Generate `APP_KEY` only for the first deployment. Replacing it later invalidates
encrypted data, signed URLs, cookies, and tokens. Store the generated value in
the host's secret manager and keep `.env` out of Git.

For every later deployment, run:

```bash
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
sh scripts/deploy-production.sh
```

When moving the production origin without replacing other secrets, use the
domain-only migration helper. It backs up `.env`, preserves `APP_KEY` and every
credential, and prints only the names of changed variables:

```bash
php scripts/migrate-production-domain.php \
  --from=automind.rafeequae.com \
  --to=automind-ai.net
php artisan config:clear
```

The production deployment script clears stale caches, validates provider
configuration without making a paid request, applies migrations, refreshes
the idempotent vehicle/symptom/maintenance reference catalog, rebuilds
Laravel's caches, and restarts queue workers.

### October 22 vehicle form release on Hostinger

Deploy the optional vehicle details migration before shipping the matching
mobile client. The update makes engine, fuel type, transmission, and mileage
nullable without changing existing records. Unknown mileage remains null in
responses and diagnostic evidence.

When Git deployment cannot run Artisan, invoke the existing CLI-only helper:

```bash
php scripts/prepare-store-release.php
```

It applies this release's migrations, clears config/routes/views, restarts
workers, and reports `vehicleDetailsOptional` and `vehicleMigrationApplied`.
Both must be true. A temporary Hostinger cron may invoke it; remove that cron
once its output confirms success. The locked, hash-marked helper is safe to
invoke again and does not expose an HTTP maintenance endpoint.

### Missing named route after a Git deployment

A Git update alone does not refresh Laravel's route cache. If `/api/v1/me`
or an avatar upload returns HTTP 500 with `Route [avatars.show] not defined`,
confirm the deployed `routes/api.php` and `AvatarController.php` include the
avatar route, then rebuild and verify the cache from the backend root:

```bash
php artisan route:cache
php artisan route:list --name=avatars.show -vv
```

`route:cache` clears the previous route cache before rebuilding it. Run it
after deployments that add named routes, or use the full deployment script
above. No database changes or repeat upload are needed when the image was
saved and the failure occurred while serializing its response; refresh the
profile after rebuilding the cache.

The vehicle catalog contains one or more production-era/body-shape records for
every model. Vehicle pictures come from reviewed, transparent cutouts imported
with `automind:import-vehicle-png` (see `docs/vehicle-png.md`). The scheduler no
longer downloads Commons photos, because those keep their backgrounds. A cutout
covers its own years and the rest of the body generation it was taken from.
Without a match, API clients receive the local make logo. The legacy photo sync
can still be run by hand:

```bash
php artisan automind:sync-vehicle-images --limit=0
```

Use `VEHICLE_IMAGE_DISK=public` with `php artisan storage:link`, or point it to
a public S3-compatible disk. The default 960-pixel thumbnails are capped at 5
MiB each. Do not remove image attribution from product surfaces; see the source
notices in `database/data/vehicle_model_sources/`.

The repository contains Apple's public root certificates under
`resources/certificates/apple`. Keep `APPLE_ROOT_CERTIFICATES_PATH` pointed at
that deployed directory; private App Store Connect keys still belong in the
host secret store and must never be committed.

After changing frontend source files, build and commit the generated assets on
a development machine with Node.js 20.19+ or 22.12+:

```bash
composer run build:production
git add public/build
```

The Docker image performs this frontend build in its own Node.js stage; do not
run the frontend build again on a PHP-only production host.

### Hosts where `proc_open` is disabled

The Composer `post-autoload-dump` hook generates Laravel's package manifest
inside the Composer process, so deployment does not require `proc_open` merely
to run `artisan package:discover`. Keep PHP's Zip extension enabled so Composer
can extract dist archives without calling an external `unzip` process. The
following command is supported on a restricted PHP installation:

```bash
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
sh scripts/deploy-production.sh
```

If it still reports `Process class relies on proc_open`, first confirm that the
deployed commit includes `App\Support\ComposerScripts::discoverPackages`,
then check `php -m | grep -i '^zip$'`. Enable Zip in the deployment PHP version
or ask the hosting provider to enable it; do not enable broad shell functions
for the web-facing PHP runtime solely to complete dependency extraction.

Verify the release before directing traffic to it:

```bash
php artisan about --only=environment
curl --fail --silent --show-error 'https://api.example.com/api/v1/health?type=liveness'
curl --fail --silent --show-error 'https://api.example.com/api/v1/health?type=readiness'
```

Replace `api.example.com` with the real API domain.

## Apache and shared hosting

The preferred Apache document root is the repository's `public/` directory.
Enable `mod_rewrite`, allow `.htaccess` overrides, and make only `storage/` and
`bootstrap/cache/` writable by the PHP process. Do not use world-writable
permissions such as `chmod 777`.

`public/.htaccess` contains Laravel routing and production response headers.
The repository-root `.htaccess` is a shared-hosting fallback when the provider
cannot point the document root directly at `public/`; it blocks application
internals and forwards requests into `public/`.

The production environment template defaults to local storage, file cache, and
database-backed sessions and queues so it works without Redis or S3. If the
host provides managed Redis, set `CACHE_STORE`, `QUEUE_CONNECTION`, and
`SESSION_DRIVER` to `redis` only after replacing `REDIS_HOST` and the related
credentials with the real connection details.

The mobile application records 16-bit PCM WAV, which the backend validates and
submits without external media tools. `ffmpeg` and `ffprobe` remain optional for
legacy compressed uploads. The application resolves them from `PATH` and the
readiness endpoint reports `checks.mediaTools=optional` when unavailable. On
hosts that support compressed uploads but do not add the tools to `PATH`, set
`FFMPEG_PATH` and `FFPROBE_PATH` to their executable absolute paths.

For the `automind-ai.net` Hostinger deployment, install the dedicated
environment template with:

```bash
read -rsp "New OpenAI API key: " AUTOMIND_NEW_OPENAI_KEY
echo
read -rp "Hostinger MySQL host: " AUTOMIND_NEW_DB_HOST
read -rp "Hostinger MySQL database: " AUTOMIND_NEW_DB_DATABASE
read -rp "Hostinger MySQL username: " AUTOMIND_NEW_DB_USERNAME
read -rsp "New MySQL password: " AUTOMIND_NEW_DB_PASSWORD
echo
AUTOMIND_OPENAI_API_KEY="$AUTOMIND_NEW_OPENAI_KEY" \
AUTOMIND_DB_HOST="$AUTOMIND_NEW_DB_HOST" \
AUTOMIND_DB_DATABASE="$AUTOMIND_NEW_DB_DATABASE" \
AUTOMIND_DB_USERNAME="$AUTOMIND_NEW_DB_USERNAME" \
AUTOMIND_DB_PASSWORD="$AUTOMIND_NEW_DB_PASSWORD" \
php scripts/install-hostinger-env.php
unset AUTOMIND_NEW_OPENAI_KEY
unset AUTOMIND_NEW_DB_HOST
unset AUTOMIND_NEW_DB_DATABASE
unset AUTOMIND_NEW_DB_USERNAME
unset AUTOMIND_NEW_DB_PASSWORD
php artisan config:clear
sh scripts/deploy-production.sh
```

The installer creates a timestamped backup, preserves the existing `APP_KEY`,
and deliberately does not preserve the old OpenAI key. The silent prompt keeps
the newly generated key out of shell history.

Apache or PHP-FPM serves the API, so do not use `php artisan serve` in
production.

## Queue workers and scheduler

Run the queue worker under Supervisor, systemd, or the hosting provider's
persistent worker feature:

```bash
php artisan queue:work redis --queue=media-processing,diagnostic-ai,price-search,notifications,maintenance-reminders,default --sleep=1 --tries=4 --timeout=240 --max-time=3600
```

When using the shared-hosting defaults, replace `redis` with `database`.
Set `QUEUE_WORKER_TIMEOUT_SECONDS=240` and the selected queue connection's
`retry_after` to at least 300 seconds (`DB_QUEUE_RETRY_AFTER=300` or
`REDIS_QUEUE_RETRY_AFTER=300`). The production preflight rejects a visibility
timeout that could release a diagnosis while its worker is still running.
On Hostinger, this must be configured as a persistent background process. A
scheduler cron by itself does not consume queued diagnostic jobs. Verify it by
submitting a diagnosis and confirming that readiness remains HTTP 200 with
`checks.queue` set to `ok`; an available database job older than 90 seconds
now makes readiness return HTTP 503.

If the Hostinger plan has no persistent worker feature, configure a separate
cron task every minute to drain the database queues. The wrapper stays alive
for 55 seconds instead of exiting when the queue is briefly empty, reducing
worst-case cron pickup delay from about one minute to only a few seconds. In hPanel, set the
schedule to once per minute and invoke the repository-owned wrapper with
`/bin/sh`. Calling the shell explicitly keeps the job working even when an
uploaded script does not retain its executable bit:

```bash
/usr/bin/flock -n /tmp/automind-queue.lock /bin/sh /home/HOSTINGER_USER/domains/DOMAIN/public_html/scripts/run-queue-cron.sh >> /dev/null 2>&1
```

This queue cron is required in addition to the scheduler cron below. Monitor
`storage/logs/laravel.log` and the readiness queue depth so failed or stalled
workers do not go unnoticed.

Configure this cron entry with the actual absolute project path:

```cron
* * * * * cd /absolute/path/to/automind_backend && php artisan schedule:run >> /dev/null 2>&1
```

### AutoMind retention review on shared hosting

The live Hostinger queue wrapper is `storage/app/private/run-queue-cron.sh`. Keep
the `automind:retention-review` invocation when updating the wrapper. It dispatches
a read-only review to `maintenance-reminders` once per daily window starting at
02:00 UTC. A missed minute is caught up on the next tick. The job records only
aggregate counts in `storage/logs/retention-review.json`. Check the window and
completion time there, plus `retention.review.completed` in the application log.
The dispatch lock expires in 15 minutes if the worker never finishes.

The review is always non-destructive, even if executed later. While
`storage/app/private/account-purge.hold` is present, the scheduled purge also
stops before deleting expired data and reports counts. Preserve this marker and
the admin and service guards during releases and restores. Do not resume deletion
without a separate review. The queue wrapper does not start the entire Laravel
scheduler or drain unrelated billing work.

## Runtime layout

- HTTPS load balancer or maintained Nginx in front of PHP-FPM.
- Managed MySQL 8.4 with strict mode, utf8mb4, point-in-time recovery, encrypted replicas/backups, and tested restores.
- Managed Redis for cache, locks, queues, and scheduler coordination; it must not be publicly reachable.
- Private S3-compatible bucket with encryption, lifecycle policy, CORS disabled unless a signed direct-upload design is introduced, and least-privilege application access.
- Horizontally scalable API instances; queue workers scaled independently by queue age. Keep the scheduler singleton through `onOneServer` locking.

The included Compose stack is a development/smoke environment. Copy `.env.example` to `.env`, fill local credentials, then run `docker compose up -d --build`, `docker compose exec app php artisan migrate --seed`, and inspect app/queue/scheduler logs. Do not use example MySQL passwords in production.

## Operations

- Probe `/health?type=liveness` for process health and `/health?type=readiness` for MySQL, Redis, storage, and queue dependencies. Health checks never call OpenAI.
- Ship structured JSON logs centrally; alert on 5xx rate, p95/p99 latency, queue delay, failed jobs, provider failure/refusal/schema rate, missing price sources, and approximate daily AI spend.
- Run `queue:work` with bounded timeout/tries and a supervisor that restarts clean exits. Use `queue:restart` during deploys.
- Run the scheduler every minute or use `schedule:work`; monitor its heartbeat. It sends maintenance reminders and enforces retention.
- Register the exact public OpenAI webhook URL and rotate its secret using an overlap window. Rotate OAuth, push, storage, database, and provider credentials with documented owners.
- Before exposing service estimates, use the audited admin endpoints to append current currency evidence at `/admin/currency-rates` and market/service-specific labor hours plus hourly-rate ranges at `/admin/labor-rate-sources`. Use canonical part codes or `default` for a whole-job labor basis; expire superseded labor records instead of silently guessing values.
- Back up before risky migrations. Verify the SQL export using `php scripts/export-mysql-schema.php --check` in the built release.

## Rollback

Keep the prior image and configuration. Stop traffic to the failed release, restart the prior image, and do not blindly roll back irreversible data migrations. Prefer forward-compatible corrective migrations. If a deployment changed prompts/models, restore the prior environment model IDs and prompt-bearing image together so AI run metadata remains reproducible.
