<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaAsset;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaAsset;
use Throwable;

final class PurgeMediaAsset implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int> */
    public array $backoff = [60, 300, 900];

    public function __construct(
        public readonly string $library,
        public readonly string $tenantId,
        public readonly int $ownerUserId,
        public readonly int $assetId,
        public readonly ?string $requestId = null,
        public readonly ?int $actorUserId = null,
        public readonly bool $bypassRetention = false,
    ) {}

    public function handle(): void
    {
        if (! in_array($this->library, ['site', 'user'], true)) {
            return;
        }

        $result = DB::transaction(function (): array {
            if ($this->library === 'user') {
                DB::table('users')->where('id', $this->ownerUserId)->lockForUpdate()->first();
            }

            $query = $this->library === 'site'
                ? SiteMediaAsset::query()->where('tenant_id', $this->tenantId)
                : UserMediaAsset::query()->where('tenant_id', $this->tenantId)->where('owner_user_id', $this->ownerUserId);

            $asset = $query->withTrashed()->lockForUpdate()->find($this->assetId);
            if ($asset === null || ! $asset->trashed()) {
                return ['status' => 'missing', 'eligible_at' => null];
            }

            if (($asset->metadata['is_system'] ?? false) === true) {
                return ['status' => 'protected', 'eligible_at' => null];
            }

            $settingsTable = $this->library === 'site' ? 'site_media_library_settings' : 'user_media_library_settings';
            $settingsQuery = DB::table($settingsTable)->where('tenant_id', $this->tenantId);
            if ($this->library === 'user') {
                $settingsQuery->where('owner_user_id', $this->ownerUserId);
            }
            $settings = $settingsQuery->first();
            $retentionDays = max(1, (int) ($settings->trash_retention_days ?? 30));
            $eligibleAt = $asset->deleted_at?->copy()->addDays($retentionDays);
            if (! $this->bypassRetention && $eligibleAt->isFuture()) {
                return ['status' => 'retention', 'eligible_at' => $eligibleAt];
            }

            if ($this->hasReferences()) {
                return ['status' => 'referenced', 'eligible_at' => null];
            }

            $paths = [];
            $this->addPath($paths, (string) $asset->storage_disk, (string) $asset->original_path);

            $versionTable = $this->library === 'site' ? 'site_media_asset_versions' : 'user_media_asset_versions';
            $versionQuery = DB::table($versionTable)
                ->where('tenant_id', $this->tenantId)
                ->where('asset_id', $this->assetId);
            if ($this->library === 'user') {
                $versionQuery->where('owner_user_id', $this->ownerUserId);
            }
            foreach ($versionQuery->get(['storage_disk', 'original_path']) as $version) {
                $this->addPath($paths, (string) $version->storage_disk, (string) $version->original_path);
            }

            $derivativeTable = $this->library === 'site' ? 'site_media_derivatives' : 'user_media_derivatives';
            $derivativeQuery = DB::table($derivativeTable)
                ->where('tenant_id', $this->tenantId)
                ->where('asset_id', $this->assetId);
            if ($this->library === 'user') {
                $derivativeQuery->where('owner_user_id', $this->ownerUserId);
            }
            foreach ($derivativeQuery->get(['storage_disk', 'storage_path']) as $derivative) {
                $this->addPath($paths, (string) $derivative->storage_disk, (string) $derivative->storage_path);
            }

            foreach ($paths as $file) {
                $disk = Storage::disk($file['disk']);
                if ($disk->exists($file['path']) && ! $disk->delete($file['path'])) {
                    throw new \RuntimeException('Physical media deletion failed.');
                }
            }

            $metadata = json_encode([
                'purged_asset_id' => $this->assetId,
                'deleted_file_count' => count($paths),
                'retention_days' => $retentionDays,
                'bypass_retention' => $this->bypassRetention,
                'operation_actor_user_id' => $this->actorUserId ?? $this->ownerUserId,
            ], JSON_THROW_ON_ERROR);

            $event = [
                'tenant_id' => $this->tenantId,
                'actor_user_id' => $this->actorUserId ?? $this->ownerUserId,
                'asset_id' => $this->assetId,
                'action' => 'asset.purged',
                'request_id' => $this->requestId,
                'metadata' => $metadata,
                'created_at' => now(),
            ];

            if ($this->library === 'site') {
                $event['folder_id'] = $asset->folder_id;
                DB::table('site_media_audit_events')->insert($event);
            } else {
                $event['owner_user_id'] = $this->ownerUserId;
                DB::table('user_media_audit_events')->insert($event);
            }

            $asset->forceDelete();

            return ['status' => 'purged', 'eligible_at' => null];
        });

        if ($result['status'] === 'retention' && $result['eligible_at'] !== null) {
            self::dispatch(
                $this->library,
                $this->tenantId,
                $this->ownerUserId,
                $this->assetId,
                $this->requestId,
                $this->actorUserId,
                $this->bypassRetention,
            )->delay($result['eligible_at']);

            return;
        }

        if (in_array($result['status'], ['protected', 'referenced'], true)) {
            Log::notice('Media asset permanent purge was blocked.', [
                'library' => $this->library,
                'tenant_id' => $this->tenantId,
                'asset_id' => $this->assetId,
                'reason' => $result['status'],
            ]);
        }
    }

    /** @param array<string, array{disk: string, path: string}> $paths */
    private function addPath(array &$paths, string $disk, string $path): void
    {
        if ($path === '') {
            return;
        }

        $disk = $disk !== '' ? $disk : 'media_private';
        $paths[$disk.'|'.$path] = ['disk' => $disk, 'path' => $path];
    }

    private function hasReferences(): bool
    {
        if ($this->library === 'site') {
            return DB::table('site_media_usages')
                ->where('tenant_id', $this->tenantId)
                ->where('asset_id', $this->assetId)
                ->exists()
                || DB::table('site_media_watermark_presets')
                    ->where('tenant_id', $this->tenantId)
                    ->where('logo_asset_id', $this->assetId)
                    ->exists();
        }

        return DB::table('users')
            ->where('id', $this->ownerUserId)
            ->where('avatar_asset_id', $this->assetId)
            ->exists()
            || DB::table('user_media_watermark_presets')
                ->where('tenant_id', $this->tenantId)
                ->where('owner_user_id', $this->ownerUserId)
                ->where('logo_asset_id', $this->assetId)
                ->exists();
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Permanent media purge failed.', [
            'library' => $this->library,
            'tenant_id' => $this->tenantId,
            'asset_id' => $this->assetId,
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
        ]);
    }
}
