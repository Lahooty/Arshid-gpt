<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Media;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Asset\Domain\Media\LibraryType;
use Modules\Asset\Domain\Watermark\WatermarkPreset;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaAsset;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaFolder;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaAsset;
use Modules\Asset\Infrastructure\Queue\ProcessMediaAssetJob;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class WatermarkPresetService
{
    /** @return list<array<string, mixed>> */
    public function list(string $tenantId, LibraryType $library, ?int $ownerId): array
    {
        $table = $library === LibraryType::SITE ? 'site_media_watermark_presets' : 'user_media_watermark_presets';
        $query = DB::table($table)->where('tenant_id', $tenantId);
        if ($library === LibraryType::USER) {
            $query->where(function ($q) use ($ownerId): void {
                $q->where('owner_user_id', $ownerId)->orWhereNull('owner_user_id');
            });
        }
        return $query->orderByDesc('is_default')->orderBy('name')->get()->map(static function ($row): array {
            $data = (array) $row;
            $data['config'] = is_array($row->config) ? $row->config : (json_decode((string) $row->config, true) ?: []);
            return $data;
        })->all();
    }

    /** @param array<string, mixed> $input
     *  @return array<string, mixed>
     */
    public function store(string $tenantId, int $actorId, LibraryType $library, ?int $ownerId, array $input): array
    {
        if ($library === LibraryType::SITE && isset($input['folder_id']) && ! SiteMediaFolder::query()->forTenant($tenantId)->whereKey($input['folder_id'])->exists()) {
            throw new NotFoundHttpException('Watermark folder not found in site media library.');
        }
        $kind = (string) $input['kind'];
        $level = (string) $input['level'];
        $text = isset($input['text']) ? (string) $input['text'] : null;
        $config = (array) ($input['config'] ?? []);
        new WatermarkPreset($kind, $level, $text, $config);

        $logoAssetId = isset($input['logo_asset_id']) ? (int) $input['logo_asset_id'] : null;
        if ($kind === 'image') {
            $logoExists = $library === LibraryType::SITE
                ? SiteMediaAsset::query()->forTenant($tenantId)->whereKey($logoAssetId)->where('mime_type', 'like', 'image/%')->exists()
                : UserMediaAsset::query()->forOwner($tenantId, (int) $ownerId)->whereKey($logoAssetId)->where('mime_type', 'like', 'image/%')->exists();
            abort_unless($logoExists, 422, 'Watermark logo must be an image in the same media library.');
        }

        $table = $library === LibraryType::SITE ? 'site_media_watermark_presets' : 'user_media_watermark_presets';
        return DB::transaction(function () use ($tenantId, $actorId, $library, $ownerId, $input, $kind, $level, $text, $config, $logoAssetId, $table): array {
            if (($input['is_default'] ?? false) === true) {
                $query = DB::table($table)->where('tenant_id', $tenantId);
                if ($library === LibraryType::USER) $query->where('owner_user_id', $ownerId);
                else $query->where('folder_id', $input['folder_id'] ?? null);
                $query->update(['is_default' => false, 'updated_at' => now()]);
            }
            $values = [
                'tenant_id' => $tenantId, 'name' => trim((string) $input['name']),
                'kind' => $kind, 'level' => $level, 'text' => $text,
                'logo_asset_id' => $logoAssetId, 'config' => json_encode($config, JSON_THROW_ON_ERROR),
                'is_default' => (bool) ($input['is_default'] ?? false),
                'config_version' => 1, 'created_at' => now(), 'updated_at' => now(),
            ];
            if ($library === LibraryType::SITE) $values['folder_id'] = $input['folder_id'] ?? null;
            else $values['owner_user_id'] = $ownerId;
            $id = DB::table($table)->insertGetId($values);
            $this->audit($tenantId, $actorId, $library, 'watermark.created', ['preset_id' => $id, 'level' => $level]);
            $this->reprocess($tenantId, $library, $ownerId, isset($input['folder_id']) ? (int) $input['folder_id'] : null);

            return (array) DB::table($table)->where('id', $id)->first();
        });
    }

    /** @param array<string, mixed> $input
     *  @return array<string, mixed>
     */
    public function update(string $tenantId, int $actorId, LibraryType $library, ?int $ownerId, int $presetId, array $input): array
    {
        $table = $library === LibraryType::SITE ? 'site_media_watermark_presets' : 'user_media_watermark_presets';
        $query = DB::table($table)->where('tenant_id', $tenantId)->where('id', $presetId);
        if ($library === LibraryType::USER) $query->where('owner_user_id', $ownerId);
        $current = $query->first();
        if ($current === null) throw new NotFoundHttpException('Watermark preset not found.');
        if ($library === LibraryType::SITE && array_key_exists('folder_id', $input) && $input['folder_id'] !== null && ! SiteMediaFolder::query()->forTenant($tenantId)->whereKey($input['folder_id'])->exists()) {
            throw new NotFoundHttpException('Watermark folder not found in site media library.');
        }
        $currentConfig = json_decode((string) $current->config, true);
        $config = array_merge(is_array($currentConfig) ? $currentConfig : [], (array) ($input['config'] ?? []));
        $kind = (string) ($input['kind'] ?? $current->kind);
        $level = (string) ($input['level'] ?? $current->level);
        $text = array_key_exists('text', $input) ? $input['text'] : $current->text;
        new WatermarkPreset($kind, $level, $text === null ? null : (string) $text, $config);
        if (($input['is_default'] ?? false) === true) {
            $defaults = DB::table($table)->where('tenant_id', $tenantId)->where('id', '<>', $presetId);
            if ($library === LibraryType::USER) $defaults->where('owner_user_id', $ownerId);
            $defaults->update(['is_default' => false, 'updated_at' => now()]);
        }
        $values = [
            'name' => $input['name'] ?? $current->name, 'kind' => $kind, 'level' => $level, 'text' => $text,
            'config' => json_encode($config, JSON_THROW_ON_ERROR),
            'is_default' => (bool) ($input['is_default'] ?? $current->is_default),
            'config_version' => (int) $current->config_version + 1, 'updated_at' => now(),
        ];
        if (array_key_exists('logo_asset_id', $input)) $values['logo_asset_id'] = $input['logo_asset_id'];
        if ($library === LibraryType::SITE && array_key_exists('folder_id', $input)) $values['folder_id'] = $input['folder_id'];
        $query->update($values);
        $this->audit($tenantId, $actorId, $library, 'watermark.updated', ['preset_id' => $presetId]);
        $this->reprocess($tenantId, $library, $ownerId, $library === LibraryType::SITE ? ($current->folder_id === null ? null : (int) $current->folder_id) : null);

        return (array) DB::table($table)->where('id', $presetId)->first();
    }


    /** Render a temporary preview without persisting the preset or modifying the source asset. */
    public function preview(string $tenantId, int $actorId, LibraryType $library, ?int $ownerId, array $input): string
    {
        $sampleId = (int) $input['sample_asset_id'];
        $asset = $library === LibraryType::SITE
            ? SiteMediaAsset::query()->forTenant($tenantId)->find($sampleId)
            : UserMediaAsset::query()->forOwner($tenantId, (int) $ownerId)->find($sampleId);
        abort_unless($asset !== null && str_starts_with((string) $asset->mime_type, 'image/'), 422, 'Preview sample must be an image in the selected library.');

        $kind = (string) $input['kind'];
        $level = (string) $input['level'];
        $text = isset($input['text']) ? (string) $input['text'] : null;
        $config = (array) ($input['config'] ?? []);
        new WatermarkPreset($kind, $level, $text, $config);
        $logoId = isset($input['logo_asset_id']) ? (int) $input['logo_asset_id'] : null;
        if ($kind === 'image') {
            $logoExists = $library === LibraryType::SITE
                ? SiteMediaAsset::query()->forTenant($tenantId)->whereKey($logoId)->where('mime_type', 'like', 'image/%')->exists()
                : UserMediaAsset::query()->forOwner($tenantId, (int) $ownerId)->whereKey($logoId)->where('mime_type', 'like', 'image/%')->exists();
            abort_unless($logoExists, 422, 'Watermark logo must be selected from the same media library.');
        }

        $table = $library === LibraryType::SITE ? 'site_media_watermark_presets' : 'user_media_watermark_presets';
        DB::beginTransaction();
        try {
            $record = [
                'tenant_id' => $tenantId,
                'name' => '__ephemeral_preview__',
                'kind' => $kind,
                'level' => $level,
                'text' => $text,
                'logo_asset_id' => $logoId,
                'config' => json_encode($config, JSON_THROW_ON_ERROR),
                'is_default' => true,
                'config_version' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if ($library === LibraryType::SITE) $record['folder_id'] = $asset->folder_id;
            else $record['owner_user_id'] = $ownerId;
            DB::table($table)->insert($record);

            $manager = new \Intervention\Image\ImageManager(new \Intervention\Image\Drivers\Gd\Driver());
            $image = $manager->read(Storage::disk((string) $asset->storage_disk)->get((string) $asset->original_path));
            $rendered = app(WatermarkRenderer::class)->apply($image, $asset, $library, 'large', $ownerId);
            return (string) $rendered->toWebp(quality: 84);
        } finally {
            DB::rollBack();
        }
    }

    public function delete(string $tenantId, int $actorId, LibraryType $library, ?int $ownerId, int $presetId): void
    {
        $table = $library === LibraryType::SITE ? 'site_media_watermark_presets' : 'user_media_watermark_presets';
        $query = DB::table($table)->where('tenant_id', $tenantId)->where('id', $presetId);
        if ($library === LibraryType::USER) $query->where('owner_user_id', $ownerId);
        $preset = $query->first();
        if ($preset === null) throw new NotFoundHttpException('Watermark preset not found.');
        $query->delete();
        $this->audit($tenantId, $actorId, $library, 'watermark.deleted', ['preset_id' => $presetId]);
        $this->reprocess($tenantId, $library, $ownerId, $library === LibraryType::SITE ? ($preset->folder_id === null ? null : (int) $preset->folder_id) : null);
    }

    private function reprocess(string $tenantId, LibraryType $library, ?int $ownerId, ?int $folderId): void
    {
        $query = $library === LibraryType::SITE
            ? SiteMediaAsset::query()->forTenant($tenantId)
            : UserMediaAsset::query()->forOwner($tenantId, (int) $ownerId);
        if ($library === LibraryType::SITE && $folderId !== null) $query->where('folder_id', $folderId);
        $query->where('processing_status', 'ready')->select('id')->orderBy('id')->chunkById(100, function ($assets) use ($tenantId, $library, $ownerId): void {
            foreach ($assets as $asset) ProcessMediaAssetJob::dispatch((int) $asset->id, $tenantId, $library->value, $ownerId);
        });
    }

    /** @param array<string, mixed> $metadata */
    private function audit(string $tenantId, int $actorId, LibraryType $library, string $action, array $metadata): void
    {
        $values = ['tenant_id' => $tenantId, 'actor_user_id' => $actorId, 'action' => $action, 'request_id' => request()->attributes->get('request_id'), 'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR), 'created_at' => now()];
        if ($library === LibraryType::SITE) DB::table('site_media_audit_events')->insert($values);
        else DB::table('user_media_audit_events')->insert([...$values, 'owner_user_id' => (int) request()->user()->getAuthIdentifier()]);
    }
}
