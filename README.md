# AutoMind AI Backend

Production-oriented Laravel 13 REST API for the AutoMind Flutter application. It provides token authentication, vehicle and maintenance management, multimodal diagnostic orchestration, strict bilingual AI reports, sourced service estimates, mechanics and appointments, notifications, admin operations, and signed OpenAI webhooks.

## Architecture

- PHP 8.3+ and Laravel 13, MySQL 8.4, Redis, Sanctum mobile tokens, private local/S3 storage.
- API responses use camelCase fields, `data`/`meta` success envelopes, stable localized error envelopes, ULIDs, UTC ISO-8601 timestamps, cursor pagination, and `X-Request-Id` correlation.
- Named queues: `media-processing`, `diagnostic-ai`, `price-search`, `notifications`, and `maintenance-reminders`.
- OpenAI API adapters are behind contracts. Diagnostic synthesis, image understanding, engine audio, spoken transcription, and web price search are distinct stages.
- Reports are strict-schema validated twice, passed through deterministic safety rules, and persisted as a normalized bilingual graph.

See [architecture](docs/architecture.md), [OpenAI integration](docs/openai-integration.md), [Twilio phone verification](docs/twilio-phone-verification.md), [notifications](docs/notifications.md), [Flutter integration](docs/flutter-integration.md), [security](docs/security.md), [deployment](docs/deployment.md), and the current [production-readiness report](docs/production-readiness-report.md).

## Local setup

```bash
composer install
cp .env.example .env
php artisan key:generate
docker compose up -d --build
docker compose exec app php artisan migrate --seed
php artisan test
php artisan queue:work redis --queue=media-processing,diagnostic-ai,price-search,notifications,maintenance-reminders
php artisan schedule:work
```

The reference seed includes 184 makes, 5,904 model nameplates, and distinct
generation/body-era records. Vehicle APIs return the correct generation photo
when available and automatically fall back to the locally hosted make logo.
Licensed Wikimedia Commons photos are filled by the scheduler, or on demand
with `php artisan automind:sync-vehicle-images --limit=0`; attribution metadata
is returned beside every model photo.

The API is served at `http://localhost:8080/api/v1`. Non-production Swagger UI is at `http://localhost:8080/docs/api`. For a host-only SQLite test run, create `database/database.sqlite`, set `DB_CONNECTION=sqlite`, then run migrations and tests.

## Configuration

Share `https://automind-ai.net/download` as the app download link after deploying
this backend. Android browsers receive a temporary redirect to Google Play;
iPhone, iPad, iPod, and Mac browsers go to the App Store (including iPads using
desktop browsing mode). Other or unidentified devices see both store links.
Detection uses the browser's User-Agent. Responses disable caching so one
device's destination is not reused for another. The store URLs default to the
AutoMind listings and can be overridden with `APP_STORE_URL` and `PLAY_STORE_URL`.

`.env.example` contains every supported variable. Production requires:

- MySQL and Redis credentials, `APP_KEY`, HTTPS `APP_URL`, and non-debug production mode.
- `OPENAI_API_KEY`, capability-verified model IDs, an optional webhook secret for signed provider events, and a versioned `OPENAI_PRICING_MODELS_JSON` snapshot from official pricing. Keep provider background mode disabled; Laravel queues orchestrate the workflow.
- S3-compatible private bucket credentials, Twilio WhatsApp Content Template credentials, Google and Apple OAuth client IDs, FCM credentials, geocoding credentials, mail transport, and exact admin CORS origins as applicable.

`ReferenceDataSeeder` contains 42 makes, 285 common models, symptoms,
maintenance services, and workshop specialties. It is idempotent and runs as
part of `sh scripts/deploy-production.sh`; demo users and the sample workshop
remain disabled in production.

Pricing JSON keys are model IDs and rates are USD per million tokens: `input`, `cachedInput`, `output`, plus optional per-call `webSearchCall`. Run `php artisan automind:check-provider-config` in deployment; it validates capabilities, endpoint, webhook, and pricing without spending API credit.

## Dashboard metrics

The `/admin` overview uses database-wide counts, refreshed on each page load.
Current users include administrators and suspended accounts, but exclude deleted
accounts. Enabled, suspended, and deleted counts are displayed separately.
“Signed in” counts enabled current users with a recorded login in the last seven
calendar days; it does not measure ongoing token activity.

Charts cover the last 7 or 30 calendar days through the current time in the
application timezone, with missing days shown as zero. Registration counts exclude
deleted accounts. AI success rate is completed runs divided by completed plus
failed runs created in the last seven days; unfinished runs are excluded and no
finished runs displays a dash. User search and status filters query all accounts
with 25 results per page. CSV export covers the visible table page.

The landing page (`resources/views/landing.blade.php`) is a scroll-driven 3D scene
built with Three.js in `resources/js/landing.js`, with text in `lang/{en,ar}/landing.php`
and app screens in `public/images/landing`. It follows the browser language, and
`?lang=en` or `?lang=ar` overrides it. Browsers without WebGL get a flat version.

The landing and download pages serve official store badge artwork locally and
render destinations from `config/public.php`; browser-local landing drafts cannot
override these links. Run `npm run build` and include `public/build` when deploying
frontend changes.

## AI and safety behavior

Uploads require explicit consent and remain private. Images are MIME/content/dimension checked, re-encoded to strip EXIF, optionally scanned by ClamAV, and bounded to six photos. Audio is bounded to one engine recording plus one spoken description and 30 seconds, then normalized with fixed FFmpeg arguments. Engine sound is analyzed as acoustic evidence; it is never treated as speech.

Analysis freezes an input manifest, uses a distributed session lock and persisted checkpoints, respects cancellation and `Retry-After`, records usage/cost metadata, enforces daily user/global budgets, and degrades honestly if price research fails. AI text and web content are always treated as untrusted evidence. Critical deterministic rules can escalate severity and force stop/tow/professional-inspection guidance.

## Localization and storage

Send `Accept-Language: ar` or `en` for app content, errors, history summaries, notifications and catalog labels. Missing or unsupported headers fall back to the authenticated account locale, then English.

Full reports, history summaries, saved reports and follow-up answers always use the current app language, regardless of the language of a typed or spoken question. Changing language selects the stored translation without rerunning AI. `inputLocale` still detects meaningful typed description or spoken transcript language for comprehension; the optional input hint is used only for technical-only input. Session `reportLocale` records the app locale at create/update/analyze time; intake report-language hints and legacy stored defaults cannot override the current request language. Spoken transcription remains automatic.

Shared JSON follows the recipient app's `Accept-Language`, then authenticated account locale, with the signed URL locale only as a fallback. Browser HTML displays the sender's signed locale despite automatic browser language headers. Keep signed URLs unchanged when requesting a different JSON display language: modifying their locale invalidates the signature.

`reportLocale` and `answerLocale` describe the actual returned prose language so clients can localize the surrounding report UI. Vehicle `displayBrand`, `displayModel`, and `displayLocale`, estimate item `displayName`, `categoryLabel`, and `unitLabel`, and report `missingEvidenceLabels` are additive display fields. Canonical identifiers stay stable; source citation titles retain their original attribution. Both report languages remain stored; missing localized nullable prose never copies English into Arabic. Wrong-language AI titles, summaries, and follow-up answers are rejected before publication. See [Flutter integration](docs/flutter-integration.md#language-resolution) for the precise policy. Raw media uses the configured private disk and short-lived signed URLs. Retention defaults are documented in [retention](docs/retention.md).

## Quality and generated artifacts

```bash
composer check
php scripts/audit-api-contract.php
php scripts/audit-postman-contract.php
php scripts/export-mysql-schema.php --check
npx --yes @redocly/cli@2.18.1 lint docs/openapi.yaml
```

The OpenAPI 3.1 source is `docs/openapi.yaml`, Postman artifacts are under `docs/postman/`, and the generated MySQL 8 snapshot is `database/schema/mysql-schema.sql`. It includes Laravel's migration ledger, so framework schema loading is safe as well as human-readable. `composer check` runs formatting, static analysis, tests, route/OpenAPI parity, and schema-export parity.

## Deployment

Use HTTPS, immutable images, external MySQL/Redis/S3, at least one worker for every named queue, one scheduler leader, encrypted backups, centralized JSON logs, health monitoring, and secret rotation. Run `php artisan migrate --force` before shifting traffic and `php artisan automind:check-provider-config` before enabling workers. See [deployment.md](docs/deployment.md) for rollback and zero-downtime details.

For a first deployment, start from `.env.production.example`. On Apache, point
the document root to `public/` when the host allows it; the root `.htaccess`
supports shared hosts that cannot change the document root. After configuring
production secrets, use `sh scripts/deploy-production.sh` for the repeatable
release steps.
