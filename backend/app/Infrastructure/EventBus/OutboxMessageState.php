<?php

declare(strict_types=1);

namespace App\Infrastructure\EventBus;

use Illuminate\Support\Facades\DB;

final class OutboxMessageState
{
    public function refresh(string $messageId): void
    {
        $deliveries = DB::table('outbox_deliveries')
            ->where('outbox_message_id', $messageId)
            ->orderByDesc('updated_at')
            ->get(['status', 'attempts', 'published_at', 'last_error', 'updated_at']);

        if ($deliveries->isEmpty()) {
            return;
        }

        $statuses = $deliveries->pluck('status')->map(static fn (mixed $status): string => (string) $status);
        $hasOpenDelivery = $statuses->contains(
            static fn (string $status): bool => ! in_array($status, ['published', 'suppressed', 'failed'], true),
        );
        $hasFailedDelivery = $statuses->contains('failed');
        $allSuppressed = $statuses->every(static fn (string $status): bool => $status === 'suppressed');

        $messageStatus = $hasOpenDelivery
            ? 'pending'
            : ($hasFailedDelivery ? 'failed' : ($allSuppressed ? 'suppressed' : 'published'));

        $publishedAt = $messageStatus === 'published'
            ? $deliveries->filter(static fn (object $delivery): bool => $delivery->published_at !== null)->max('published_at')
            : null;
        $lastError = $deliveries->first(
            static fn (object $delivery): bool => $delivery->last_error !== null,
        )?->last_error;

        DB::table('outbox_messages')->where('id', $messageId)->update([
            'status' => $messageStatus,
            'attempts' => (int) $deliveries->sum(static fn (object $delivery): int => (int) $delivery->attempts),
            'published_at' => $publishedAt,
            'last_error' => $lastError,
            'updated_at' => now(),
        ]);
    }
}
