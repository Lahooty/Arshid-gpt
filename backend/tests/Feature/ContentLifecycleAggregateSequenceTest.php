<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Infrastructure\EventBus\OutboxMessageWriter;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Content\Integration\Events\ContentPageDeleted;
use Modules\Content\Integration\Events\ContentPagePublished;
use Modules\Content\Integration\Events\ContentPageUnpublished;
use Tests\TestCase;

final class ContentLifecycleAggregateSequenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_writer_assigns_monotonic_versions_to_one_page_lifecycle(): void
    {
        $tenantId = (string) Str::uuid();
        $writer = app(OutboxMessageWriter::class);
        $events = [
            new ContentPagePublished(200, 'Page', 'page', new DateTimeImmutable('now')),
            new ContentPageUnpublished(200, new DateTimeImmutable('now')),
            new ContentPageDeleted(200, new DateTimeImmutable('now')),
        ];

        foreach ($events as $event) {
            DB::transaction(fn () => $writer->record($event, $tenantId));
        }

        $messages = DB::table('outbox_messages')
            ->where('tenant_id', $tenantId)
            ->orderBy('created_at')
            ->get();

        self::assertCount(3, $messages);
        self::assertSame([1, 2, 3], $messages->map(function ($message): int {
            $payload = json_decode((string) $message->payload, true, 512, JSON_THROW_ON_ERROR);

            return (int) $payload['_aggregate']['version'];
        })->sort()->values()->all());
    }
}
