<?php

declare(strict_types=1);

namespace App\Http\Controllers\Automation;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Identity\Application\Account\CurrentAccount;

final class AutomationCampaignController extends Controller
{
    public function index(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $this->authorizeManager($request, $accounts);
        $campaigns = DB::table('automation_campaigns')->orderByDesc('updated_at')->paginate(25);

        return response()->json([
            'campaigns' => $campaigns->getCollection()->map(fn (object $campaign): array => $this->present($campaign))->values(),
            'pagination' => ['current_page' => $campaigns->currentPage(), 'last_page' => $campaigns->lastPage(), 'per_page' => $campaigns->perPage(), 'total' => $campaigns->total()],
        ]);
    }

    public function store(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $this->authorizeManager($request, $accounts);
        $data = $this->validateCampaign($request);
        $id = (string) Str::uuid();
        $now = now();
        $campaign = DB::transaction(function () use ($request, $data, $id, $now): object {
            DB::table('automation_campaigns')->insert([
                'id' => $id, 'name' => $data['name'], 'description' => $data['description'] ?? null,
                'trigger_type' => $data['trigger_type'], 'trigger_config' => json_encode($data['trigger_config'], JSON_THROW_ON_ERROR),
                'audience_config' => json_encode($data['audience_config'], JSON_THROW_ON_ERROR),
                'channels' => json_encode(array_values(array_unique($data['channels'])), JSON_THROW_ON_ERROR),
                'template_snapshot' => json_encode($data['template_snapshot'], JSON_THROW_ON_ERROR), 'timezone' => $data['timezone'],
                'starts_at' => $data['starts_at'] ?? null, 'ends_at' => $data['ends_at'] ?? null, 'status' => 'draft', 'version' => 1,
                'created_by_user_id' => (int) $request->user()->getAuthIdentifier(), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit($request, 'automation.campaign.created', $id);

            return DB::table('automation_campaigns')->where('id', $id)->firstOrFail();
        });

        return response()->json(['campaign' => $this->present($campaign)], 201);
    }

    public function update(Request $request, string $campaignId, CurrentAccount $accounts): JsonResponse
    {
        $this->authorizeManager($request, $accounts);
        $data = $this->validateCampaign($request, false);
        $campaign = DB::transaction(function () use ($request, $campaignId, $data): object {
            $current = DB::table('automation_campaigns')->where('id', $campaignId)->lockForUpdate()->first();
            abort_if($current === null, 404);
            abort_if($current->status === 'active', 409, 'Pause an active campaign before editing it.');

            $updates = [
                'name' => $data['name'] ?? $current->name, 'description' => $data['description'] ?? $current->description,
                'trigger_type' => $data['trigger_type'] ?? $current->trigger_type, 'timezone' => $data['timezone'] ?? $current->timezone,
                'starts_at' => array_key_exists('starts_at', $data) ? $data['starts_at'] : $current->starts_at,
                'ends_at' => array_key_exists('ends_at', $data) ? $data['ends_at'] : $current->ends_at,
                'version' => ((int) $current->version) + 1, 'updated_at' => now(),
            ];
            foreach (['trigger_config', 'audience_config', 'channels', 'template_snapshot'] as $field) {
                if (array_key_exists($field, $data)) {
                    $value = $field === 'channels' ? array_values(array_unique($data[$field])) : $data[$field];
                    $updates[$field] = json_encode($value, JSON_THROW_ON_ERROR);
                }
            }

            $updated = DB::table('automation_campaigns')
                ->where('id', $campaignId)
                ->where('version', (int) $current->version)
                ->update($updates);
            abort_unless($updated === 1, 409, 'Campaign changed while this request was being processed.');

            $this->audit($request, 'automation.campaign.updated', $campaignId);

            return DB::table('automation_campaigns')->where('id', $campaignId)->firstOrFail();
        });

        return response()->json(['campaign' => $this->present($campaign)]);
    }

    public function activate(Request $request, string $campaignId, CurrentAccount $accounts): JsonResponse
    {
        $this->authorizeManager($request, $accounts);
        $campaign = DB::transaction(function () use ($request, $campaignId): object {
            $current = DB::table('automation_campaigns')->where('id', $campaignId)->lockForUpdate()->first();
            abort_if($current === null, 404);
            abort_unless(in_array($current->status, ['draft', 'paused'], true), 409);
            foreach (['trigger_config', 'audience_config', 'channels', 'template_snapshot'] as $field) {
                $value = json_decode((string) $current->{$field}, true);
                abort_if(! is_array($value) || $value === [], 422, 'Campaign configuration is incomplete.');
            }

            $updated = DB::table('automation_campaigns')
                ->where('id', $campaignId)
                ->where('status', $current->status)
                ->where('version', (int) $current->version)
                ->update(['status' => 'active', 'updated_at' => now()]);
            abort_unless($updated === 1, 409, 'Campaign changed while this request was being processed.');

            $this->audit($request, 'automation.campaign.activated', $campaignId);

            return DB::table('automation_campaigns')->where('id', $campaignId)->firstOrFail();
        });

        return response()->json(['campaign' => $this->present($campaign)]);
    }

    public function pause(Request $request, string $campaignId, CurrentAccount $accounts): JsonResponse
    {
        return $this->changeStatus($request, $campaignId, $accounts, ['active'], 'paused');
    }

    public function archive(Request $request, string $campaignId, CurrentAccount $accounts): JsonResponse
    {
        return $this->changeStatus($request, $campaignId, $accounts, ['draft', 'paused'], 'archived');
    }

    /** @return array<string, mixed> */
    private function validateCampaign(Request $request, bool $required = true): array
    {
        $presence = $required ? 'required' : 'sometimes';

        return $request->validate([
            'name' => [$presence, 'string', 'min:2', 'max:160'], 'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'trigger_type' => [$presence, 'in:calendar,relative,event'], 'trigger_config' => [$presence, 'array', 'min:1', 'max:30'],
            'audience_config' => [$presence, 'array', 'min:1', 'max:30'], 'channels' => [$presence, 'array', 'min:1', 'max:3'],
            'channels.*' => ['required', 'in:sms,voice,email', 'distinct'], 'template_snapshot' => [$presence, 'array', 'min:1', 'max:30'],
            'template_snapshot.subject' => ['sometimes', 'nullable', 'string', 'max:190'], 'template_snapshot.body' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'template_snapshot.html' => ['sometimes', 'nullable', 'string', 'max:30000'], 'timezone' => [$presence, 'timezone'],
            'starts_at' => ['sometimes', 'nullable', 'date'], 'ends_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:starts_at'],
        ]);
    }

    /** @param list<string> $allowed */
    private function changeStatus(Request $request, string $campaignId, CurrentAccount $accounts, array $allowed, string $status): JsonResponse
    {
        $this->authorizeManager($request, $accounts);
        $campaign = DB::transaction(function () use ($request, $campaignId, $allowed, $status): object {
            $current = DB::table('automation_campaigns')->where('id', $campaignId)->lockForUpdate()->first();
            abort_if($current === null, 404);
            abort_unless(in_array($current->status, $allowed, true), 409);

            $updated = DB::table('automation_campaigns')
                ->where('id', $campaignId)
                ->where('status', $current->status)
                ->where('version', (int) $current->version)
                ->update(['status' => $status, 'updated_at' => now()]);
            abort_unless($updated === 1, 409, 'Campaign changed while this request was being processed.');

            $this->audit($request, 'automation.campaign.'.$status, $campaignId);

            return DB::table('automation_campaigns')->where('id', $campaignId)->firstOrFail();
        });

        return response()->json(['campaign' => $this->present($campaign)]);
    }

    private function authorizeManager(Request $request, CurrentAccount $accounts): void
    {
        $userId = (int) $request->user()->getAuthIdentifier();
        $installation = $accounts->forUser($userId);
        abort_if($installation === null, 403, 'Account access denied.');
        $isOwner = $installation->owner_user_id === $userId;
        $isVerifiedSuperAdmin = DB::table('identity_super_admins')
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->exists();

        abort_unless($isOwner || $isVerifiedSuperAdmin, 403, 'Only the Owner or an active verified Super Admin may manage campaigns.');
    }

    /** @return array<string, mixed> */
    private function present(object $campaign): array
    {
        return [
            'id' => $campaign->id, 'name' => $campaign->name, 'description' => $campaign->description, 'trigger_type' => $campaign->trigger_type,
            'trigger_config' => json_decode((string) $campaign->trigger_config, true), 'audience_config' => json_decode((string) $campaign->audience_config, true),
            'channels' => json_decode((string) $campaign->channels, true), 'template_snapshot' => json_decode((string) $campaign->template_snapshot, true),
            'timezone' => $campaign->timezone, 'starts_at' => $campaign->starts_at, 'ends_at' => $campaign->ends_at, 'status' => $campaign->status,
            'version' => (int) $campaign->version, 'created_at' => $campaign->created_at, 'updated_at' => $campaign->updated_at,
        ];
    }

    private function audit(Request $request, string $event, string $campaignId): void
    {
        DB::table('automation_campaign_audit_events')->insert([
            'actor_user_id' => (int) $request->user()->getAuthIdentifier(), 'campaign_id' => $campaignId,
            'event_key' => $event, 'metadata' => json_encode(['campaign_id' => $campaignId], JSON_THROW_ON_ERROR),
            'ip_address' => $request->ip(), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 512), 'occurred_at' => now(),
        ]);
    }
}
