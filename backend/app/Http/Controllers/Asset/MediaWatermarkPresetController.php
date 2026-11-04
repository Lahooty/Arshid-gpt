<?php

declare(strict_types=1);

namespace App\Http\Controllers\Asset;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Account\CurrentAccount;

final class MediaWatermarkPresetController extends Controller
{
    public function index(Request $request, string $library, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId, $userId] = $this->identity($request, $library, $accounts);
        $query = DB::table($this->table($library))->where('tenant_id', $tenantId);
        if ($library === 'user') {
            $query->where('owner_user_id', $userId);
        }

        return response()->json(['presets' => $query->orderByDesc('is_default')->orderBy('name')->get()]);
    }

    public function store(Request $request, string $library, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId, $userId] = $this->identity($request, $library, $accounts);
        $data = $this->validated($request, $library, $tenantId, $userId);
        $table = $this->table($library);

        $id = DB::transaction(function () use ($data, $table, $library, $tenantId, $userId, $request): int {
            if ($data['is_default'] ?? false) {
                $defaults = DB::table($table)->where('tenant_id', $tenantId);
                if ($library === 'user') {
                    $defaults->where('owner_user_id', $userId);
                } else {
                    $defaults->where('folder_id', $data['folder_id'] ?? null);
                }
                $defaults->update(['is_default' => false, 'updated_at' => now()]);
            }

            $attributes = [
                'tenant_id' => $tenantId,
                'name' => $data['name'],
                'kind' => $data['kind'],
                'level' => $data['level'],
                'text' => $data['text'] ?? null,
                'logo_asset_id' => $data['logo_asset_id'] ?? null,
                'config' => json_encode($data['config'] ?? [], JSON_THROW_ON_ERROR),
                'is_default' => $data['is_default'] ?? false,
                'config_version' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if ($library === 'site') {
                $attributes['folder_id'] = $data['folder_id'] ?? null;
            } else {
                $attributes['owner_user_id'] = $userId;
            }

            $id = (int) DB::table($table)->insertGetId($attributes);
            $this->audit($library, $tenantId, $userId, 'watermark.preset.created', $id, $request);

            return $id;
        });

        return response()->json(['preset' => DB::table($table)->where('id', $id)->first()], 201);
    }

    public function update(Request $request, string $library, int $presetId, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId, $userId] = $this->identity($request, $library, $accounts);
        $table = $this->table($library);
        $query = DB::table($table)->where('tenant_id', $tenantId)->where('id', $presetId);
        if ($library === 'user') {
            $query->where('owner_user_id', $userId);
        }
        $existing = $query->first();
        if ($existing === null) {
            return response()->json(['message' => 'قالب واترمارک پیدا نشد.'], 404);
        }

        $data = $this->validated($request, $library, $tenantId, $userId, true);
        DB::transaction(function () use ($data, $table, $library, $tenantId, $userId, $presetId, $request, $existing): void {
            if (($data['is_default'] ?? false) === true) {
                $defaults = DB::table($table)->where('tenant_id', $tenantId)->where('id', '<>', $presetId);
                if ($library === 'user') {
                    $defaults->where('owner_user_id', $userId);
                } else {
                    $defaults->where('folder_id', $data['folder_id'] ?? $existing->folder_id);
                }
                $defaults->update(['is_default' => false, 'updated_at' => now()]);
            }

            $updates = [];
            foreach (['name', 'kind', 'level', 'text', 'logo_asset_id', 'is_default', 'folder_id'] as $field) {
                if (array_key_exists($field, $data) && ! ($library === 'user' && $field === 'folder_id')) {
                    $updates[$field] = $data[$field];
                }
            }
            if (array_key_exists('config', $data)) {
                $updates['config'] = json_encode($data['config'], JSON_THROW_ON_ERROR);
            }
            if ($updates === []) {
                return;
            }
            $updates['config_version'] = (int) $existing->config_version + 1;
            $updates['updated_at'] = now();
            DB::table($table)->where('tenant_id', $tenantId)->where('id', $presetId)->update($updates);
            $this->audit($library, $tenantId, $userId, 'watermark.preset.updated', $presetId, $request);
        });

        return response()->json(['preset' => DB::table($table)->where('id', $presetId)->first()]);
    }

    public function destroy(Request $request, string $library, int $presetId, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId, $userId] = $this->identity($request, $library, $accounts);
        $table = $this->table($library);
        $query = DB::table($table)->where('tenant_id', $tenantId)->where('id', $presetId);
        if ($library === 'user') {
            $query->where('owner_user_id', $userId);
        }
        if ($query->first() === null) {
            return response()->json(['message' => 'قالب واترمارک پیدا نشد.'], 404);
        }

        $derivatives = DB::table($library === 'site' ? 'site_media_derivatives' : 'user_media_derivatives')
            ->where('tenant_id', $tenantId)->where('watermark_preset_key', (string) $presetId);
        if ($library === 'user') {
            $derivatives->where('owner_user_id', $userId);
        }
        if ($derivatives->exists()) {
            return response()->json(['message' => 'قالب به مشتقات موجود ارجاع دارد و قابل حذف نیست.'], 409);
        }

        DB::transaction(function () use ($query, $library, $tenantId, $userId, $presetId, $request): void {
            $query->delete();
            $this->audit($library, $tenantId, $userId, 'watermark.preset.deleted', $presetId, $request);
        });

        return response()->json(['message' => 'قالب واترمارک حذف شد.']);
    }

    private function validated(Request $request, string $library, string $tenantId, int $userId, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';
        $rules = [
            'name' => [$required, 'string', 'min:2', 'max:120'],
            'kind' => [$required, 'in:text,image'],
            'level' => [$required, 'in:random,hard,light,super_light'],
            'text' => ['sometimes', 'nullable', 'string', 'max:500'],
            'logo_asset_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'config' => ['sometimes', 'array'],
            'config.opacity' => ['sometimes', 'numeric', 'between:0.01,1'],
            'config.scale' => ['sometimes', 'numeric', 'between:0.04,0.5'],
            'config.rotation' => ['sometimes', 'numeric', 'between:-180,180'],
            'config.edge_padding' => ['sometimes', 'integer', 'between:4,200'],
            'config.tile_spacing' => ['sometimes', 'integer', 'between:20,1000'],
            'config.tile' => ['sometimes', 'boolean'],
            'config.placement' => ['sometimes', 'in:top-left,top-right,bottom-left,bottom-right,center'],
            'config.position' => ['sometimes', 'in:top-left,top-right,bottom-left,bottom-right,center'],
            'config.font_size' => ['sometimes', 'integer', 'between:10,160'],
            'config.color' => ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'is_default' => ['sometimes', 'boolean'],
        ];
        if ($library === 'site') {
            $rules['folder_id'] = ['sometimes', 'nullable', 'integer', 'min:1'];
        }

        $data = $request->validate($rules);
        if (isset($data['folder_id']) && $library === 'site' && $data['folder_id'] !== null) {
            abort_unless(DB::table('site_media_folders')->where('id', $data['folder_id'])->where('tenant_id', $tenantId)->exists(), 404, 'پوشه پیدا نشد.');
        }
        if (isset($data['logo_asset_id']) && $data['logo_asset_id'] !== null) {
            $logo = DB::table($library === 'site' ? 'site_media_assets' : 'user_media_assets')
                ->where('id', $data['logo_asset_id'])->where('tenant_id', $tenantId)->whereNull('deleted_at');
            if ($library === 'user') {
                $logo->where('owner_user_id', $userId);
            }
            abort_unless($logo->where('mime_type', 'like', 'image/%')->exists(), 422, 'لوگوی انتخاب‌شده در همین کتابخانه موجود نیست.');
        }
        $kind = $data['kind'] ?? null;
        if (! $partial && $kind === 'text' && trim((string) ($data['text'] ?? '')) === '') {
            abort(422, 'متن واترمارک الزامی است.');
        }
        if (! $partial && $kind === 'image' && empty($data['logo_asset_id'])) {
            abort(422, 'انتخاب لوگوی واترمارک الزامی است.');
        }

        return $data;
    }

    private function identity(Request $request, string $library, CurrentAccount $accounts): array
    {
        abort_unless(in_array($library, ['site', 'user'], true), 404);
        $userId = (int) $request->user()->getAuthIdentifier();
        $account = $accounts->forUser($userId);
        abort_if($account === null, 403, 'حساب کاربری معتبر نیست.');

        return [(string) $account->tenant_id, $userId];
    }

    private function table(string $library): string
    {
        return $library === 'site' ? 'site_media_watermark_presets' : 'user_media_watermark_presets';
    }

    private function audit(string $library, string $tenantId, int $userId, string $action, int $presetId, Request $request): void
    {
        $attributes = [
            'tenant_id' => $tenantId,
            'actor_user_id' => $userId,
            'asset_id' => null,
            'action' => $action,
            'request_id' => $request->attributes->get('request_id'),
            'metadata' => json_encode(['preset_id' => $presetId], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ];
        if ($library === 'site') {
            DB::table('site_media_audit_events')->insert($attributes);
        } else {
            $attributes['owner_user_id'] = $userId;
            DB::table('user_media_audit_events')->insert($attributes);
        }
    }
}
