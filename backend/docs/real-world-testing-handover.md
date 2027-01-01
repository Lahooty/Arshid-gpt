# Arshida Backend — Controlled Real-World Testing Handover

**Baseline commit:** fb7c571499c70cca204781f2ce278784d49aafbb  
**CI run:** [#2785](https://github.com/Lahooty/Arshid-gpt/actions/runs/53163263925)  
**CI result:** Success on the exact baseline commit.

## 1. What this handover certifies

This handover closes the identified remaining work from architecture stages 1, 2, and 3:

### Stage 1 — Identity and site ownership

- Site type migration creation is serialized against the single installation's site profile row.
- A request that races with another site type change is rejected with HTTP 409 rather than creating a second migration from stale state.
- The database's unique active migration lock remains the final integrity guard.
- Site identity partial updates now merge against the latest locked database row inside a transaction. Concurrent updates to different fields no longer overwrite each other's changes.
- Site identity requires non-empty name and title and accepts only the supported active and maintenance states.
- Existing site type migration history, owner permissions, and user authorization data are retained.

### Stage 2 — Domain layer

- Content page lifecycle decisions are centralized in a framework-independent Domain policy.
- Unknown current statuses, target statuses, and review decisions fail closed.
- The policy is used by the save, submit, and review application use cases.
- Crop policy rejects unknown or malformed modes instead of treating them as free crop.
- Media transfer policy rejects negative usage counts and prevents moving assets that still have active references.
- Existing Application-level policy facades remain as compatibility adapters. They are not duplicate business-rule implementations.

No API routes or controllers were merged or removed. Content, identity, settings, and asset responsibilities remain separate. Historical records and business capabilities were not removed as a shortcut.

## 2. Automated verification

The successful CI run on the baseline commit completed:

- Bootstrap preflight and bootstrap tooling tests.
- PostgreSQL 16 migrations.
- Redis connectivity and cache smoke test.
- Laravel Pint formatting.
- PHPStan static analysis.
- Unit and feature tests against PostgreSQL.
- Real media conversion integration tests.
- Architecture boundary tests.

CI runtime used Ubuntu 24.04, PHP 8.4, PostgreSQL 16, Redis 7, Imagick, FFmpeg/FFprobe, and LibreOffice.

This is automated verification, not proof of production capacity, external provider credentials, real email/SMS delivery, backup recovery, or frontend acceptance.

## 3. Staging infrastructure

Use an isolated staging installation and a dedicated database. Do not point the first real-world test at production data.

Required baseline:

- PHP 8.4 with pdo_pgsql, pgsql, redis, gd, fileinfo, exif, and imagick.
- ClamAV 1.5 `clamd` with current signature databases; the scanner fails closed when the daemon is unavailable.
- PostgreSQL 16.
- Redis 7.
- FFmpeg and FFprobe.
- LibreOffice Writer / soffice for document conversion.
- A process supervisor for Laravel queue workers.
- HTTPS termination and a persistent writable storage volume.

The CI workflow is the source of truth for the currently verified PHP extensions and media binaries.

For the repository's Docker Compose stack, run from the repository root:

~~~bash
cp backend/.env.example backend/.env
# Set APP_KEY, DB_PASSWORD, REDIS_PASSWORD, and APP_URL in backend/.env.
docker compose --env-file backend/.env config --quiet
docker compose --env-file backend/.env up --build -d
~~~

Compose injects the same database and optional Redis credentials into the backing services and PHP runtime. It overrides the in-container database and Redis hosts with the Compose service names. PHP-FPM is configured to retain container environment variables. Do not run Compose without `--env-file backend/.env`.

The runtime image excludes local `.env` files. PHP accepts uploads up to 100 MB with a 110 MB request body limit; Nginx uses the same request ceiling and a 600-second upstream timeout. Laravel storage is on a persistent shared volume, the bootstrap cache is ephemeral, and Redis persistence is enabled. PostgreSQL and Redis host ports are bound to loopback; ClamAV is internal to the Compose network. Set a strong `REDIS_PASSWORD` for staging rather than leaving the example value `null`.

## 4. Staging environment configuration

Create the environment file from .env.example, then set values appropriate to the staging host. Never commit the real .env file or credentials.

Recommended staging values:

~~~dotenv
APP_ENV=staging
APP_DEBUG=false
APP_URL=https://<staging-host>
APP_KEY=<generate-once-and-store-securely>

DB_CONNECTION=pgsql
DB_HOST=<postgres-host>
DB_PORT=5432
DB_DATABASE=<dedicated-staging-database>
DB_USERNAME=<staging-database-user>
DB_PASSWORD=<strong-secret>

CACHE_STORE=redis
SESSION_DRIVER=redis
QUEUE_CONNECTION=redis
REDIS_CLIENT=phpredis
REDIS_HOST=<redis-host>
REDIS_PORT=6379
REDIS_PASSWORD=<redis-secret>

REDIS_QUEUE_RETRY_AFTER=960
MALWARE_SCAN_CLAMAV_SOCKET=tcp://<private-clamav-host>:3310
MALWARE_SCAN_CLAMAV_TIMEOUT=300
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax

LOG_CHANNEL=stack
LOG_LEVEL=info
FILESYSTEM_DISK=local
~~~

Configure a real mail transport only after confirming the staging sender and recipient policy. Keep SMS, OTP, webhook, and external integration credentials separate from production credentials. If S3 is used, create a dedicated staging bucket and restrict its access.

Generate the application key once for this installation. Do not regenerate it during ordinary deployments because encrypted application data and sessions may become unreadable.

## 5. Deployment sequence

Run from the backend directory:

~~~bash
composer install --no-dev --prefer-dist --optimize-autoloader
php artisan about
php artisan migrate:status
php artisan migrate --force
php artisan config:cache
php artisan storage:link
~~~

Before migrations:

1. Take a PostgreSQL backup and verify that the backup file is readable.
2. Confirm that this is the intended staging database.
3. Review migration output. Single-installation conversion migrations deliberately stop when conflicting legacy records exist; do not bypass those preflight errors or delete records to force a migration.
4. Keep the backup until the test cycle and restore check are complete.

Start a supervised queue worker:

~~~bash
php artisan queue:work redis --queue=automation,default --sleep=1 --tries=3 --timeout=900 --max-time=3600
~~~

The Redis queue configuration currently defaults to a 960-second retry window, which is longer than the 900-second site migration job timeout. Keep that ordering if either value is changed. The worker must be restarted after deployments that change code or configuration.

After deployment, verify:

~~~bash
php artisan about
php artisan migrate:status
php artisan queue:failed
~~~

Also confirm that the worker is running, Redis is reachable, PostgreSQL accepts connections, storage is writable, and application logs are being collected. The ClamAV TCP endpoint must remain on a private, trusted network: clamd TCP connections are not authenticated or encrypted. Reserve sufficient memory for ClamAV (the upstream Docker guidance recommends 4 GB).

## 6. Controlled real-world test plan

Use synthetic accounts and non-sensitive test data.

### Identity and permissions

- Bootstrap the installation Owner.
- Sign in as Owner, Admin, Manager, Operator, and Viewer test users.
- Verify role permissions, explicit user allow/deny overrides, and Owner-only operations.
- Verify that non-owners cannot retry or inspect owner-only site type migration operations.
- Verify member deletion preview, ownership transfer, and retained audit/history records before testing deletion itself.

### Site settings

- Read and patch site identity fields independently.
- Patch name, then title, then a nullable field; verify earlier fields remain unchanged.
- Verify invalid identity status and empty required fields are rejected.
- Test each supported site type on a disposable staging database.
- Verify warning and confirmation responses before starting a migration.
- Verify that a second site type change is blocked while a migration is running or failed.
- Verify completion, failure reporting, and retry from a failed checkpoint.

Do not run the full site-type migration matrix against a database containing real user data.

### Content lifecycle

- Create a draft page and update it.
- Submit a draft for review.
- Approve a waiting page and verify publication.
- Reject a waiting page with a reason and verify the reason is retained.
- Reopen rejected content as draft and resubmit it.
- Confirm waiting pages cannot be edited, invalid transitions are rejected, and moderation/author/ownership history remains available.
- Verify published and unpublished events reach their intended consumers.

### Media and documents

- Upload supported image, video, and document formats.
- Verify generated derivatives and document conversions.
- Test free crop, fixed crop, invalid crop mode, and unsupported ratio behavior.
- Verify an unused asset can be moved and an asset with active references is copied rather than moved.
- Verify private media is not publicly accessible without authorization.
- Test restore, version history, and deletion/purge only with disposable test assets.

### Queue and event delivery

- Verify queued site type migration completes and reports progress.
- Verify event outbox records and delivery records are created atomically.
- Test retry behavior with a deliberately failing staging consumer.
- Verify failed jobs are visible and can be safely retried.
- Confirm duplicate delivery does not duplicate business effects.

### Recovery and operations

- Take a staging database backup and restore it to a separate disposable database.
- Verify storage/media backup and restore separately from the database.
- Restart PHP workers and queue workers and confirm they recover cleanly.
- Confirm logs, failed jobs, queue depth, disk capacity, and database capacity are observable.

## 7. Stop conditions

Stop the test and preserve logs if any of the following occurs:

- A migration reports a data collision or an unexpected schema change.
- A site type migration remains running without a live worker.
- A queue job repeats business effects or advances progress incorrectly.
- An authorization check grants access to a non-authorized user.
- A media asset becomes publicly accessible unexpectedly.
- A history, moderation, ownership, or delivery record disappears.
- A restore test fails.

Do not resolve these conditions by deleting history, disabling authorization, skipping migrations, or changing production data manually.

## 8. Stage 3 — Application Layer audit

The Application Layer audit is complete for the backend scope covered by this repository and branch.

- Cross-module Application dependencies now use explicit Integration contracts instead of depending directly on another module's Application implementation.
- Content uses Asset integration contracts for page media, comment attachments, and user avatars.
- Content uses Identity integration contracts for permission checks and user identity lookups. Content no longer joins or queries the Identity-owned users table directly for comment author status or ownership-history display data.
- URL uses a Settings integration contract for URL configuration.
- Content page Save, Submit, Review, and Delete operations use the ContentPageRepository. State-changing operations lock the page row within the transaction, and moderation and author history are persisted through the repository.
- URL identity mutations use locked repository lookups. URL content tombstones are written through the URL repository.
- Deleting a comment or its replies removes active media-usage rows while preserving attachment IDs in moderation-history snapshots.
- Architecture tests enforce cross-module Application boundaries, Content-to-Identity lookup boundaries, and repository access for page lifecycle use cases.

The full CI run [#2840](https://github.com/Lahooty/Arshid-gpt/actions/runs/53167262554) completed successfully on commit `9dcd4d0`: PostgreSQL 16 migrations, Redis checks, Pint, PHPStan, Unit and Feature tests, real media conversion integration tests, and architecture boundary tests. The only subsequent code commit, `57b2d18`, was produced by Pint and contains formatting changes only.

## 10. Stage 4 — Infrastructure verification

**Status:** Backend infrastructure baseline verified for controlled staging/UAT; not a production-readiness certification.  
**Verified code commit:** `4b513884a17ba1fee0a4cf29076857ee60182a9b`  
**CI run:** [#2921](https://github.com/Lahooty/Arshid-gpt/actions/runs/53176435986) — success on the exact commit.  
**CI jobs:** `backend` and `bootstrap` both completed successfully.

The infrastructure changes and checks covered by this run include:

- Docker Compose configuration validation and PostgreSQL/Redis startup smoke checks using non-default database and user names, plus authenticated Redis connectivity.
- Runtime image build; verification that local `.env` files are excluded, PHP-FPM passes container environment variables, and Laravel storage/cache paths are owned by the runtime user.
- Verification of FFmpeg, FFprobe, and LibreOffice availability in the runtime image.
- Verification of PHP upload/request limits and Nginx configuration syntax.
- PostgreSQL migrations, Redis connectivity/cache smoke test, Pint, PHPStan, unit/feature tests, real media conversion integration tests, and architecture boundary tests.
- PostgreSQL Compose healthcheck now reads the configured `POSTGRES_USER` and `POSTGRES_DB` rather than assuming the default `arshida` values.
- Redis persistence and optional password authentication are configured; PostgreSQL and Redis host ports bind to loopback.
- The queue worker consumes both `automation` and `default` queues; asynchronous queue connections defer dispatch until the database transaction commits.
- The scheduler runs the outbox relay and media recovery/reconciliation commands. Outbox delivery state is aggregated back to the parent message, and correlation/causation IDs are carried in the published event envelope.
- ClamAV is reached over the private Compose TCP network; the scanner supports both TCP and Unix socket endpoints and fails closed when the endpoint is unavailable or its verdict is indeterminate.
- Media purge recovery uses a durable path manifest and blocks unsafe completion when a missing asset has no verifiable deletion manifest.

### Stage 4 operational acceptance limits

The CI run verifies the repository's automated build and test gates. It does not execute a live deployment on the user's staging host and does not certify:

- Production or staging DNS, TLS certificates, firewall policy, host hardening, or secret rotation.
- ClamAV signature freshness or real malware-detection acceptance using the staging daemon.
- Real mail/SMS/provider delivery or external integration credentials.
- Backup scheduling, off-host retention, or a successful database and media restore drill.
- Production traffic capacity, load, soak, disaster recovery, or monitoring/alert routing.

Before production use, deploy to an isolated staging host, set unique strong secrets, verify ClamAV readiness and scan behavior, exercise the queue/scheduler, and complete database plus media backup/restore drills. Keep this handover as the controlled staging/UAT checklist; do not interpret CI success as production approval.

## 9. Release boundary and remaining work

Stages 1, 2, and 3 of the backend architecture audit are complete. This does **not** certify the whole product as production-ready.

The frontend repository/branch and end-to-end browser journeys still require their own verification. External mail/SMS providers, production secrets, backup automation, capacity/load behavior, and production deployment topology have not been certified by the backend CI run.

The next step is controlled staging/UAT using this document. Production release should wait until frontend end-to-end verification, provider integration checks, backup/restore validation, and operational capacity checks are complete.
