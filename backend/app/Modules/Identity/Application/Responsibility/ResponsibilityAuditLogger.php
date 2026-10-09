<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Responsibility;

use Illuminate\Support\Facades\DB;

final class ResponsibilityAuditLogger
{
    /** @param array<string, mixed> $details */
    public function record(
        string $tenantId,
        ?int $actorUserId,
        string $eventKey,
        ?int $subjectUserId = null,
        ?int $responsibilityId = null,
        ?int $assignmentId = null,
        array $details = [],
    ): void {
        DB::table('identity_responsibility_audit_events')->insert([
            'tenant_id' => $tenantId,
            'actor_user_id' => $actorUserId,
            'subject_user_id' => $subjectUserId,
            'responsibility_id' => $responsibilityId,
            'assignment_id' => $assignmentId,
            'event_key' => $eventKey,
            'details' => $details === [] ? null : json_encode($details, JSON_THROW_ON_ERROR),
            'request_id' => app()->bound('request') ? request()->header('X-Request-Id') : null,
            'occurred_at' => now(),
            'created_at' => now(),
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    public function list(string $tenantId, int $limit = 100): array
    {
        return DB::table('identity_responsibility_audit_events')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('occurred_at')
            ->limit(min(max($limit, 1), 200))
            ->get()
            ->map(function (object $event): array {
                $item = (array) $event;
                $item['details'] = $item['details'] === null ? null : json_decode((string) $item['details'], true);

                return $item;
            })->all();
    }
}
