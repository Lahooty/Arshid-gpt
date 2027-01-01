<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaAsset;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaAsset;
use RuntimeException;
use Throwable;

final class PurgeMediaAsset implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int> */
    public array $backoff = [60, 300, 900];

    public readonly string $operationKey;

    public function __construct(
        public readonly string $library,
        public readonly int $ownerUserId,
        public readonly int $assetId,
        public readonly ?string $requestId = null,
        public readonly ?int $actorUserId = null,
        public readonly bool $bypassRetention = false,
        ?string $operationKey = null,
        public readonly bool $finalizeTransferDestination = false,
        public readonly ?string $transferOperationKey = null,
    ) {
        if (! in_array($this->library, ['site', 'user'], true)) {
            throw new InvalidArgumentException('Unsupported media library for permanent purge.');
        }

        // A purge is one deletion generation, not a permanent lock on this asset ID.
        // Request IDs make normal API dispatches deterministic; UUID fallback keeps
        // manually-created jobs distinct. Recovery dispatch passes the persisted key.
        $generation = $this->requestId ?? (string) Str::uuid();
        $this->operationKey = $operationKey ?? hash(
            'sha256',
            $this->library.'|'.$this->assetId.'|'.$generation,
        );
    }

    public function handle(): void
    {
        if (! in_array($this->library, ['site', 'user'], true)) {
            return;
        }

        $operationKey = $this->operationKey();

        $prepared = DB::transaction(function () use ($operationKey): array {
            DB::table('media_asset_purge_operations')->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'operation_key' => $operationKey,
                'library' => $this->library,
                'owner_user_id' => $this->library === 'user' ? $this->ownerUserId : null,
                'asset_id' => $this->assetId,
                'request_id' => $this->requestId,
                'actor_user_id' => $this->actorUserId ?? $this->ownerUserId,
                'bypass_retention' => $this->bypassRetention,
                'status' => 'pending',
                'path_manifest' => json_encode([], JSON_THROW_ON_ERROR),
                'deleted_paths' => json_encode([], JSON_THROW_ON_ERROR),
                'attempts' => 0,
                'available_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $operation = DB::table('media_asset_purge_operations')
                ->where('operation_key', $operationKey)
                ->lockForUpdate()
                ->first();

            if ($operation === null) {
                throw new RuntimeException('The durable media purge operation could not be loaded.');
            }

            if ($operation->status === 'completed' || $operation->status === 'cancelled') {
                return ['status' => $operation->status, 'eligible_at' => null];
            }

            $asset = $this->assetQuery()->withTrashed()->lockForUpdate()->find($this->assetId);

            if ($asset === null) {
                if ($this->finalizeTransferDestination) {
                    throw new RuntimeException('The transfer source disappeared before its staged destination could be finalized.');
                }

                $manifest = $this->decodePathsOrBlock($operation->path_manifest, $operationKey);
                if ($manifest === null) {
                    return ['status' => 'blocked', 'eligible_at' => null];
                }
                if ($manifest === []) {
                    DB::table('media_asset_purge_operations')->where('operation_key', $operationKey)->update([
                        'status' => 'blocked',
                        'last_error' => 'The asset is missing and its purge manifest is empty; physical deletion cannot be verified.',
                        'available_at' => null,
                        'updated_at' => now(),
                    ]);

                    return ['status' => 'blocked', 'eligible_at' => null];
                }

                DB::table('media_asset_purge_operations')->where('operation_key', $operationKey)->update([
                    'status' => 'deleting',
                    'attempts' => DB::raw('attempts + 1'),
                    'started_at' => now(),
                    'available_at' => null,
                    'updated_at' => now(),
                ]);

                return ['status' => 'ready', 'eligible_at' => null];
            }

            if (! $asset->trashed()) {
                DB::table('media_asset_purge_operations')->where('operation_key', $operationKey)->update([
                    'status' => 'cancelled',
                    'last_error' => 'The asset was restored before physical purge began.',
                    'available_at' => null,
                    'updated_at' => now(),
                ]);

                return ['status' => 'cancelled', 'eligible_at' => null];
            }

            if (($asset->metadata['is_system'] ?? false) === true) {
                $this->setOperationStatus($operationKey, 'blocked', 'System assets cannot be permanently purged.');

                return ['status' => 'blocked', 'eligible_at' => null];
            }

            $settingsTable = $this->library === 'site'
                ? 'site_media_library_settings'
                : 'user_media_library_settings';
            $settingsQuery = DB::table($settingsTable);
            if ($this->library === 'user') {
                $settingsQuery->where('owner_user_id', $this->ownerUserId);
            }
            $settings = $settingsQuery->first();
            $retentionDays = max(1, (int) ($settings->trash_retention_days ?? 30));
            $eligibleAt = $asset->deleted_at?->copy()->addDays($retentionDays);

            if (! $this->bypassRetention && $eligibleAt->isFuture()) {
                DB::table('media_asset_purge_operations')->where('operation_key', $operationKey)->update([
                    'status' => 'waiting_retention',
                    'available_at' => $eligibleAt,
                    'updated_at' => now(),
                ]);

                return ['status' => 'retention', 'eligible_at' => $eligibleAt];
            }

            if ($this->hasProtectedReferences()) {
                $this->setOperationStatus($operationKey, 'blocked', 'Protected media references still exist.');

                return ['status' => 'blocked', 'eligible_at' => null];
            }

            $manifest = $this->decodePathsOrBlock($operation->path_manifest, $operationKey);
            if ($manifest === null) {
                return ['status' => 'blocked', 'eligible_at' => null];
            }
            if ($manifest === []) {
                $manifest = $this->buildPathManifest($asset);
            }

            DB::table('media_asset_purge_operations')->where('operation_key', $operationKey)->update([
                'status' => 'deleting',
                'path_manifest' => json_encode($manifest, JSON_THROW_ON_ERROR),
                'attempts' => DB::raw('attempts + 1'),
                'started_at' => now(),
                'available_at' => null,
                'last_error' => null,
                'updated_at' => now(),
            ]);

            return ['status' => 'ready', 'eligible_at' => null];
        });

        if ($prepared['status'] === 'retention' && $prepared['eligible_at'] !== null) {
            self::dispatch(
                $this->library,
                $this->ownerUserId,
                $this->assetId,
                $this->requestId,
                $this->actorUserId,
                $this->bypassRetention,
            )->delay($prepared['eligible_at']);

            return;
        }

        if ($prepared['status'] !== 'ready') {
            if ($prepared['status'] === 'blocked') {
                Log::notice('Media asset permanent purge was blocked.', [
                    'library' => $this->library,
                    'asset_id' => $this->assetId,
                ]);
            }

            return;
        }

        try {
            DB::transaction(function () use ($operationKey): void {
                $operation = DB::table('media_asset_purge_operations')
                    ->where('operation_key', $operationKey)
                    ->lockForUpdate()
                    ->first();

                if ($operation === null || $operation->status === 'completed') {
                    return;
                }

                $asset = $this->assetQuery()->withTrashed()->lockForUpdate()->find($this->assetId);

                if ($asset === null && $this->finalizeTransferDestination) {
                    throw new RuntimeException('The transfer source disappeared before the destination commit could be finalized.');
                }

                if ($asset !== null && ! $asset->trashed()) {
                    DB::table('media_asset_purge_operations')->where('operation_key', $operationKey)->update([
                        'status' => 'cancelled',
                        'last_error' => 'The asset was restored before physical purge began.',
                        'available_at' => null,
                        'updated_at' => now(),
                    ]);

                    return;
                }

                // Recheck while holding the asset row lock. FK-backed reference writers
                // cannot insert a new reference between this check and forceDelete().
                if ($asset !== null && $this->hasProtectedReferences()) {
                    DB::table('media_asset_purge_operations')->where('operation_key', $operationKey)->update([
                        'status' => 'blocked',
                        'last_error' => 'Protected media references appeared before physical purge.',
                        'available_at' => null,
                        'updated_at' => now(),
                    ]);

                    return;
                }

                $manifest = $this->decodePathsOrBlock($operation->path_manifest, $operationKey);
                if ($manifest === null) {
                    return;
                }
                foreach ($manifest as $file) {
                    $disk = Storage::disk($file['disk']);
                    if ($disk->exists($file['path'])) {
                        $this->deleteAndVerify($disk, $file['path']);
                    }
                }

                if ($asset !== null) {
                    $metadata = json_encode([
                        'purged_asset_id' => $this->assetId,
                        'deleted_file_count' => count($manifest),
                        'retention_days' => $this->retentionDays(),
                        'bypass_retention' => $this->bypassRetention,
                        'operation_actor_user_id' => $this->actorUserId ?? $this->ownerUserId,
                        'purge_operation_key' => $operationKey,
                    ], JSON_THROW_ON_ERROR);

                    $event = [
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

                    // Finalize the staged destination and audit rows before the source FK is nulled.
                    if ($this->finalizeTransferDestination) {
                        $this->finalizeTransferDestination();
                    }

                    $asset->forceDelete();
                }

                DB::table('media_asset_purge_operations')->where('operation_key', $operationKey)->update([
                    'status' => 'completed',
                    'completed_at' => now(),
                    'available_at' => null,
                    'last_error' => null,
                    'updated_at' => now(),
                ]);
            });
        } catch (Throwable $exception) {
            try {
                DB::table('media_asset_purge_operations')->where('operation_key', $operationKey)->update([
                    'status' => 'retryable',
                    'available_at' => now()->addMinute(),
                    'last_error' => mb_substr($exception->getMessage(), 0, 4000),
                    'updated_at' => now(),
                ]);
            } catch (Throwable $ledgerException) {
                Log::critical('Media purge failed and its recovery ledger could not be updated.', [
                    'operation_key' => $operationKey,
                    'purge_exception' => $exception::class,
                    'ledger_exception' => $ledgerException::class,
                ]);
            }

            throw $exception;
        }
    }

    private function finalizeTransferDestination(): void
    {
        $lineageQuery = DB::table('media_asset_transfer_lineages')

            ->where('source_library', $this->library)
            ->where('source_asset_id', $this->assetId)
            ->where('operation', 'move');
        if ($this->transferOperationKey !== null) {
            $lineageQuery->where('transfer_operation_key', $this->transferOperationKey);
        } else {
            $lineageQuery->whereNull('transfer_operation_key')->orderByDesc('created_at');
        }
        $lineage = $lineageQuery->first();

        if ($lineage === null) {
            throw new RuntimeException('The transfer lineage is missing; source purge cannot be committed.');
        }

        $destination = $lineage->destination_library === 'site'
            ? SiteMediaAsset::query()->find((int) $lineage->destination_asset_id)
            : UserMediaAsset::query()

                ->where('owner_user_id', (int) $lineage->destination_owner_user_id)
                ->find((int) $lineage->destination_asset_id);

        if ($destination === null) {
            throw new RuntimeException('The staged transfer destination is missing; source purge cannot be committed.');
        }

        $metadata = is_array($destination->metadata) ? $destination->metadata : [];
        $originalStatus = $metadata['transfer_pending_original_status'] ?? null;

        if ($destination->processing_status !== 'transfer_pending' || ! is_string($originalStatus) || $originalStatus === '') {
            throw new RuntimeException('The staged transfer destination is not in a valid pending state.');
        }

        unset($metadata['transfer_pending_original_status']);
        $destination->forceFill([
            'processing_status' => $originalStatus,
            'metadata' => $metadata,
        ])->save();

        $sourceAuditTable = $this->library === 'site' ? 'site_media_audit_events' : 'user_media_audit_events';
        $destinationAuditTable = $lineage->destination_library === 'site' ? 'site_media_audit_events' : 'user_media_audit_events';
        $sourceStagedAction = $this->library === 'site' ? 'asset.transfer_staged_to_user_media' : 'asset.transfer_staged_to_site_media';
        $destinationStagedAction = $this->library === 'site' ? 'asset.transfer_staged_from_site_media' : 'asset.transfer_staged_from_user_media';
        $sourceCompletedAction = $this->library === 'site' ? 'asset.transferred_to_user_media' : 'asset.transferred_to_site_media';
        $destinationCompletedAction = $this->library === 'site' ? 'asset.received_from_site_media' : 'asset.received_from_user_media';

        DB::table($sourceAuditTable)

            ->where('asset_id', $this->assetId)
            ->where('action', $sourceStagedAction)
            ->update(['action' => $sourceCompletedAction]);

        DB::table($destinationAuditTable)

            ->where('asset_id', (int) $lineage->destination_asset_id)
            ->where('action', $destinationStagedAction)
            ->update(['action' => $destinationCompletedAction]);
    }

    private function deleteAndVerify(FilesystemAdapter $disk, string $path): void
    {
        // Treat an already-missing object as a successful retry. The durable manifest
        // lets the next attempt continue after a partial storage deletion.
        $disk->delete($path);

        if ($disk->exists($path)) {
            throw new RuntimeException('Physical media deletion failed.');
        }
    }

    /** @return array<int, array{disk: string, path: string}> */
    private function buildPathManifest(SiteMediaAsset|UserMediaAsset $asset): array
    {
        $paths = [];
        $this->addPath($paths, (string) $asset->storage_disk, (string) $asset->original_path);

        $versionTable = $this->library === 'site' ? 'site_media_asset_versions' : 'user_media_asset_versions';
        $versions = DB::table($versionTable)

            ->where('asset_id', $this->assetId);
        if ($this->library === 'user') {
            $versions->where('owner_user_id', $this->ownerUserId);
        }
        foreach ($versions->get(['storage_disk', 'original_path']) as $version) {
            $this->addPath($paths, (string) $version->storage_disk, (string) $version->original_path);
        }

        $derivativeTable = $this->library === 'site' ? 'site_media_derivatives' : 'user_media_derivatives';
        $derivatives = DB::table($derivativeTable)

            ->where('asset_id', $this->assetId);
        if ($this->library === 'user') {
            $derivatives->where('owner_user_id', $this->ownerUserId);
        }
        foreach ($derivatives->get(['storage_disk', 'storage_path']) as $derivative) {
            $this->addPath($paths, (string) $derivative->storage_disk, (string) $derivative->storage_path);
        }

        return array_values($paths);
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

    /** @return array<int, array{disk: string, path: string}>|null */
    private function decodePathsOrBlock(mixed $value, string $operationKey): ?array
    {
        try {
            return $this->decodePaths($value);
        } catch (RuntimeException $exception) {
            $this->setOperationStatus($operationKey, 'blocked', $exception->getMessage());

            return null;
        }
    }

    /** @return array<int, array{disk: string, path: string}> */
    private function decodePaths(mixed $value): array
    {
        if (is_array($value)) {
            $decoded = $value;
        } elseif (is_string($value) && trim($value) !== '') {
            try {
                $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new RuntimeException('The media purge path manifest contains invalid JSON.', previous: $exception);
            }
        } else {
            $decoded = [];
        }

        if (! is_array($decoded)) {
            throw new RuntimeException('The media purge path manifest must be an array.');
        }

        $paths = [];
        foreach ($decoded as $item) {
            if (! is_array($item)
                || ! isset($item['disk'], $item['path'])
                || ! is_string($item['disk'])
                || ! is_string($item['path'])
                || $item['disk'] === ''
                || $item['path'] === '') {
                throw new RuntimeException('The media purge path manifest contains an invalid entry.');
            }

            $paths[$item['disk'].'|'.$item['path']] = [
                'disk' => $item['disk'],
                'path' => $item['path'],
            ];
        }

        return array_values($paths);
    }

    private function hasProtectedReferences(): bool
    {
        $hasKnownReference = $this->library === 'site'
            ? DB::table('site_media_usages')

                ->where('asset_id', $this->assetId)
                ->exists()
                || DB::table('site_media_watermark_presets')

                    ->where('logo_asset_id', $this->assetId)
                    ->exists()
            : DB::table('users')
                ->where('avatar_asset_id', $this->assetId)
                ->exists()
                || DB::table('user_media_watermark_presets')

                    ->where('owner_user_id', $this->ownerUserId)
                    ->where('logo_asset_id', $this->assetId)
                    ->exists();

        // Apply the schema-driven fail-closed check to both libraries.
        return $hasKnownReference || $this->hasUnclassifiedForeignKeyReferences();
    }

    /**
     * Fail closed for any FK-backed reference not explicitly classified as an
     * owned child or retained audit record. This makes future schema additions
     * visible to purge safety without relying on column-name guesses.
     */
    private function hasUnclassifiedForeignKeyReferences(): bool
    {
        $assetTable = $this->library === 'site' ? 'site_media_assets' : 'user_media_assets';
        $ownedTables = [
            'site_media_asset_versions',
            'site_media_derivatives',
            'user_media_asset_versions',
            'user_media_derivatives',
            'site_media_audit_events',
            'user_media_audit_events',
        ];

        $schema = DB::connection()->getSchemaBuilder();
        try {
            $tables = $schema->getTables();
        } catch (Throwable $exception) {
            Log::warning('Media purge could not inspect foreign-key references; deletion is blocked.', [
                'library' => $this->library,
                'asset_id' => $this->assetId,
                'exception' => $exception::class,
            ]);

            return true;
        }

        try {
            foreach ($tables as $table) {
                $tableName = $table['name'];

                $normalizedTableName = str_contains($tableName, '.')
                    ? substr($tableName, strrpos($tableName, '.') + 1)
                    : $tableName;
                if (in_array($normalizedTableName, $ownedTables, true)) {
                    continue;
                }

                foreach ($schema->getForeignKeys($tableName) as $foreignKey) {
                    $foreignTable = $foreignKey['foreign_table'];
                    $normalizedForeignTable = str_contains($foreignTable, '.')
                        ? substr($foreignTable, (int) strrpos($foreignTable, '.') + 1)
                        : $foreignTable;
                    if ($normalizedForeignTable !== $assetTable) {
                        continue;
                    }

                    $columns = $foreignKey['columns'];
                    $foreignColumns = $foreignKey['foreign_columns'];
                    if (count($columns) !== 1 || ($foreignColumns[0] ?? null) !== 'id') {
                        return true;
                    }

                    $localColumn = $columns[0];

                    if (DB::table($tableName)->where($localColumn, $this->assetId)->exists()) {
                        return true;
                    }
                }
            }

        } catch (Throwable $exception) {
            Log::warning('Media purge foreign-key inspection failed; deletion is blocked.', [
                'library' => $this->library,
                'asset_id' => $this->assetId,
                'exception' => $exception::class,
            ]);

            return true;
        }

        return false;
    }

    /** @return Builder<SiteMediaAsset>|Builder<UserMediaAsset> */
    private function assetQuery(): Builder
    {
        return $this->library === 'site'
            ? SiteMediaAsset::query()
            : UserMediaAsset::query()->where('owner_user_id', $this->ownerUserId);
    }

    private function retentionDays(): int
    {
        $table = $this->library === 'site' ? 'site_media_library_settings' : 'user_media_library_settings';
        $query = DB::table($table);
        if ($this->library === 'user') {
            $query->where('owner_user_id', $this->ownerUserId);
        }

        return max(1, (int) ($query->value('trash_retention_days') ?? 30));
    }

    private function operationKey(): string
    {
        return $this->operationKey;
    }

    private function setOperationStatus(string $operationKey, string $status, string $message): void
    {
        DB::table('media_asset_purge_operations')->where('operation_key', $operationKey)->update([
            'status' => $status,
            'last_error' => $message,
            'available_at' => null,
            'updated_at' => now(),
        ]);
    }

    public function failed(Throwable $exception): void
    {
        try {
            DB::table('media_asset_purge_operations')->where('operation_key', $this->operationKey())->update([
                'status' => 'failed',
                'available_at' => now()->addMinutes(15),
                'last_error' => mb_substr($exception->getMessage(), 0, 4000),
                'updated_at' => now(),
            ]);
        } catch (Throwable $ledgerException) {
            Log::critical('Exhausted media purge retries could not be recorded.', [
                'library' => $this->library,
                'asset_id' => $this->assetId,
                'exception' => $ledgerException::class,
            ]);
        }

        Log::error('Permanent media purge failed.', [
            'library' => $this->library,
            'asset_id' => $this->assetId,
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
        ]);
    }
}
