# Phase 2 — Internal Integration Operations

## Scope and evidence

This phase covers the integration contracts and runtime paths that exist in the backend today. It does not invent event contracts for Contexts that do not yet expose a real domain capability.

| Source | Contract | Version | Destination | Consumer |
|---|---|---:|---|---|
| Content | `content.page.published` | 1 | URL | `url.sync-published-content.v1` |
| Content | `content.page.unpublished` | 1 | URL | `url.sync-published-content.v1` |
| Content | `content.page.deleted` | 1 | URL | `url.sync-published-content.v1` |

The three lifecycle contracts share one aggregate stream: `content.page`. The transactional writer assigns the aggregate version inside the domain transaction. The URL consumer stores message receipts and aggregate offsets, rejects gaps, and applies each version in order.

## Runtime path

1. The source Context changes its domain state and calls `EventBus::publish` in the same database transaction.
2. `DatabaseEventBus` delegates to `OutboxMessageWriter`; writing outside a transaction is rejected.
3. The writer persists the versioned event and its independent delivery records in the transactional outbox.
4. The scheduled `event-bus:relay` command claims due deliveries with PostgreSQL `FOR UPDATE SKIP LOCKED`, dispatches `IntegrationEventPublished`, and records success or retry state.
5. The registered URL consumer validates the schema version and payload, records its idempotency receipt, checks aggregate order, and updates URL identity in one transaction.
6. Failed deliveries are retried with backoff and moved to `failed` after the configured maximum attempts. Stale processing claims are recoverable.

Consumers are synchronous in the current outbox relay process. The Laravel queue worker is a separate runtime for classes dispatched to Laravel's queue; it is not misrepresented as the outbox consumer. Automation campaign triggers and run preparation are installation-wide: campaign records, audit history, scheduled runs, and idempotency keys do not carry a tenant partition. The due-run dispatcher joins campaign/run records by campaign identity and version, and queued preparation jobs address a run directly.

## Runtime processes

The Compose stack defines three distinct application processes:

- `app`: PHP-FPM request handling.
- `event-scheduler`: `php artisan schedule:work`; drives the ten-second outbox relay schedule.
- `queue-worker`: `php artisan queue:work redis --queue=automation,default --sleep=1 --tries=3 --timeout=900 --max-time=3600`; handles queued Laravel jobs.

Start the stack:

```bash
docker compose up -d --build
```

Inspect scheduled tasks and process logs:

```bash
docker compose exec app php artisan schedule:list
docker compose logs -f event-scheduler queue-worker
```

Run a one-shot relay for diagnosis:

```bash
docker compose exec app php artisan event-bus:relay --limit=100
```

Inspect failed Laravel queue jobs:

```bash
docker compose exec app php artisan queue:failed
```

Run one scheduler service per deployment environment. Keep PostgreSQL and Redis reachable by all application processes, persist their data, and configure the production environment through deployment secrets rather than the development credentials in the repository Compose file.

## Acceptance evidence

Automated evidence lives in:

- `tests/Feature/EventBus/OutboxRelayTest.php`
- `tests/Feature/ContentLifecycleAggregateSequenceTest.php`
- `tests/Feature/ContentUrlAggregateOrderingTest.php`
- `tests/Feature/ContentPagesApiTest.php`
- `tests/Feature/Automation/AutomationCampaignApiTest.php`
- `tests/Feature/Automation/AutomationCampaignQueueTest.php`
- `tests/Feature/Database/AutomationSingleInstallationMigrationTest.php`
- `tests/Feature/Database/AutomationSingleInstallationMigrationSafetyTest.php`

The end-to-end Content → URL tests exercise publication through the outbox relay into URL identity, replay idempotency, slug changes and redirects, unpublishing, and deletion lifecycle behavior.

## Explicit operational boundary

Compose now starts the scheduler and queue worker as persistent services. CI can verify application behavior and scheduler registration, but it cannot prove that a production host is running these processes continuously. Production runtime acceptance requires deployment, healthy process checks, and a live outbox smoke test on the actual server. No production deployment is performed by this change.

## Extension rule

A new Context-to-Context connection is not considered implemented until it has a versioned contract, a real adapter path, a registered destination consumer, the single-installation boundary, idempotency, ordering rules where aggregate order matters, and an end-to-end test. Add it to the matrix above only when those artifacts exist.
