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

            if ($event->eventType === 'content.page.published') {
                $this->identities->synchronizePublishedContent(
                    tenantId: $event->tenantId,
                    contentId: (string) $pageId,
                    slug: (string) $event->payload['slug'],
                    seoTitle: (string) $event->payload['title'],
                );

                return;
            }

            if ($event->eventType === 'content.page.deleted') {
                $this->identities->deleteContent($event->tenantId, (string) $pageId);

                return;
            }

            $this->identities->unpublishContent(
                tenantId: $event->tenantId,
                contentId: (string) $pageId,
            );
        });
    }
}
