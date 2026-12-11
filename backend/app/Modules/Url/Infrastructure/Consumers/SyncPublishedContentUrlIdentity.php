<?php

declare(strict_types=1);

namespace Modules\Url\Infrastructure\Consumers;

use App\Infrastructure\EventBus\IntegrationEventPublished;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Url\Application\UrlIdentityService;
use RuntimeException;

final readonly class SyncPublishedContentUrlIdentity
{
    private const CONSUMER = 'url.sync-published-content.v1';

    public function __construct(
        private UrlIdentityService $identities,
    ) {}

    public function handle(IntegrationEventPublished $event): void
    {
        if ($event->channel !== 'replication'
            || ! in_array($event->eventType, [
                'content.page.published',
                'content.page.unpublished',
                'content.page.deleted',
            ], true)) {
            return;
        }

        if ($event->schemaVersion !== 1) {
            throw new RuntimeException('Unsupported content page lifecycle event schema version.');
        }

        $pageId = $event->payload['page_id'] ?? null;
        if (! is_int($pageId) && (! is_string($pageId) || ! ctype_digit($pageId))) {
            throw new InvalidArgumentException('Content page lifecycle event requires a numeric page_id.');
        }

        if ((int) $pageId < 1) {
            throw new InvalidArgumentException('Content page lifecycle event page_id must be positive.');
        }

        if ($event->eventType === 'content.page.published') {
            $title = $event->payload['title'] ?? null;
            $slug = $event->payload['slug'] ?? null;
            if (! is_string($title) || trim($title) === '' || ! is_string($slug) || trim($slug) === '') {
                throw new InvalidArgumentException('Published content event payload is invalid.');
            }
        }

        DB::transaction(function () use ($event, $pageId): void {
            $inserted = DB::table('integration_consumer_receipts')->insertOrIgnore([
                'consumer' => self::CONSUMER,
                'message_id' => $event->messageId,
                'tenant_id' => $event->tenantId,
                'processed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted === 0) {
                return;
            }

            $aggregate = $event->payload['_aggregate'] ?? null;
            $aggregateVersion = null;
            $aggregateOffsetId = null;

            if ($aggregate !== null) {
                if (! is_array($aggregate)
                    || ($aggregate['type'] ?? null) !== 'content.page'
                    || ($aggregate['id'] ?? null) !== (string) $pageId
                    || ! is_int($aggregate['version'] ?? null)
                    || $aggregate['version'] < 1) {
                    throw new InvalidArgumentException('Content page aggregate sequence metadata is invalid.');
                }

                $aggregateVersion = $aggregate['version'];
                DB::table('integration_consumer_aggregate_offsets')->insertOrIgnore([
                    'consumer' => self::CONSUMER,
                    'tenant_id' => $event->tenantId,
                    'aggregate_type' => 'content.page',
                    'aggregate_id' => (string) $pageId,
                    'last_version' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $offset = DB::table('integration_consumer_aggregate_offsets')
                    ->where('consumer', self::CONSUMER)
                    ->where('tenant_id', $event->tenantId)
                    ->where('aggregate_type', 'content.page')
                    ->where('aggregate_id', (string) $pageId)
                    ->lockForUpdate()
                    ->first();

                if ($offset === null) {
                    throw new RuntimeException('Content page consumer sequence offset could not be loaded.');
                }

                $aggregateOffsetId = $offset->id;
                $lastVersion = (int) $offset->last_version;

                if ($aggregateVersion <= $lastVersion) {
                    return;
                }

                if ($aggregateVersion !== $lastVersion + 1) {
                    throw new RuntimeException('Content page lifecycle event arrived out of aggregate order.');
                }
            }

            if ($event->eventType === 'content.page.published') {
                $this->identities->synchronizePublishedContent(
                    tenantId: $event->tenantId,
                    contentId: (string) $pageId,
                    slug: (string) $event->payload['slug'],
                    seoTitle: (string) $event->payload['title'],
                );
            } elseif ($event->eventType === 'content.page.deleted') {
                $this->identities->deleteContent($event->tenantId, (string) $pageId);
            } else {
                $this->identities->unpublishContent(
                    tenantId: $event->tenantId,
                    contentId: (string) $pageId,
                );
            }

            if ($aggregateVersion !== null && $aggregateOffsetId !== null) {
                DB::table('integration_consumer_aggregate_offsets')
                    ->where('id', $aggregateOffsetId)
                    ->update(['last_version' => $aggregateVersion, 'updated_at' => now()]);
            }
        });
    }
}
