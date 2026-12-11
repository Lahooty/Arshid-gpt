<?php

declare(strict_types=1);

namespace Modules\Content\Application\Page;

use Illuminate\Support\Facades\DB;

final readonly class GetContentPageModerationHistory
{
    /** @return list<array<string, mixed>>|null */
    public function execute(string $tenantId, int $pageId): ?array
    {
        $exists = DB::table('content_pages')
            ->where('tenant_id', $tenantId)
            ->where('id', $pageId)
            ->exists();

        if (! $exists) {
            return null;
        }

        return DB::table('content_page_moderation_history as history')
            ->leftJoin('users as actor', 'actor.id', '=', 'history.actor_user_id')
            ->where('history.tenant_id', $tenantId)
            ->where('history.content_page_id', $pageId)
            ->orderBy('history.created_at')
            ->orderBy('history.id')
            ->get([
                'history.id',
                'history.from_status',
                'history.to_status',
                'history.note',
                'history.actor_user_id',
                'actor.name as actor_name',
                'actor.username as actor_username',
                'history.created_at',
            ])
            ->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'from_status' => (string) $row->from_status,
                'to_status' => (string) $row->to_status,
                'note' => $row->note,
                'actor_user_id' => (int) $row->actor_user_id,
                'actor_name' => $row->actor_name,
                'actor_username' => $row->actor_username,
                'created_at' => (string) $row->created_at,
            ])
            ->all();
    }
}
