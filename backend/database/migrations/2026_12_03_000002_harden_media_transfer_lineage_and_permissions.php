<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const NEW_PERMISSION = 'user_media.assets.restore_original_owner';

    private const REGISTRY_KEYS = [
        'site_media.assets.purge',
        'user_media.assets.purge',
        'user_media.assets.view_all',
        self::NEW_PERMISSION,
    ];

    public function up(): void
    {
        Schema::create('media_asset_transfer_lineages', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->char('lineage_id', 64);
            $table->string('source_library', 16);
            $table->unsignedBigInteger('source_asset_id');
            $table->unsignedBigInteger('source_owner_user_id')->nullable();
            $table->string('destination_library', 16);
            $table->unsignedBigInteger('destination_asset_id');
            $table->unsignedBigInteger('destination_owner_user_id')->nullable();
            $table->unsignedBigInteger('original_owner_user_id')->nullable();
            $table->unsignedBigInteger('operation_actor_user_id')->nullable();
            $table->string('operation', 16);
            $table->string('request_id', 100)->nullable();
            $table->timestampsTz();
            $table->unique(
                ['tenant_id', 'lineage_id', 'destination_library'],
                'media_asset_transfer_lineage_destination_unique',
            );
            $table->index(
                ['tenant_id', 'destination_library', 'destination_asset_id'],
                'media_asset_transfer_lineage_destination_lookup',
            );
            $table->index(
                ['tenant_id', 'source_library', 'source_asset_id'],
                'media_asset_transfer_lineage_source_lookup',
            );
        });

        $this->backfillExistingLineages();

        DB::table('identity_permissions')->updateOrInsert(
            ['key' => self::NEW_PERMISSION],
            [
                'resource' => 'user_media.assets',
                'action' => 'restore_original_owner',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );

        if (Schema::hasTable('identity_operation_permission_keys')) {
            foreach (self::REGISTRY_KEYS as $key) {
                DB::table('identity_operation_permission_keys')->insertOrIgnore(['key' => $key]);
            }
        }
    }

    public function down(): void
    {
        $keepNewPermission = false;
        if (Schema::hasTable('identity_permissions')) {
            $permissionId = DB::table('identity_permissions')->where('key', self::NEW_PERMISSION)->value('id');
            if ($permissionId !== null) {
                $keepNewPermission = DB::table('identity_role_permissions')->where('permission_id', $permissionId)->exists()
                    || DB::table('identity_user_permission_overrides')->where('permission_id', $permissionId)->exists()
                    || (Schema::hasTable('identity_responsibility_permissions')
                        && DB::table('identity_responsibility_permissions')->where('permission_id', $permissionId)->exists());
                if (! $keepNewPermission) {
                    DB::table('identity_permissions')->where('id', $permissionId)->delete();
                }
            }
        }

        if (Schema::hasTable('identity_operation_permission_keys')) {
            $keysToRemove = array_values(array_filter(
                self::REGISTRY_KEYS,
                fn (string $key): bool => $key !== self::NEW_PERMISSION || ! $keepNewPermission,
            ));
            DB::table('identity_operation_permission_keys')->whereIn('key', $keysToRemove)->delete();
        }

        Schema::dropIfExists('media_asset_transfer_lineages');
    }

    private function backfillExistingLineages(): void
    {
        DB::table('site_media_assets')->orderBy('id')->chunkById(500, function ($assets): void {
            foreach ($assets as $asset) {
                $metadata = $this->decodeMetadata($asset->metadata);
                $origin = is_array($metadata['transferred_from'] ?? null) ? $metadata['transferred_from'] : [];
                if (($origin['library'] ?? null) !== 'user' || ! isset($origin['asset_id'])) {
                    continue;
                }

                $sourceAssetId = (int) $origin['asset_id'];
                $originalOwnerId = isset($origin['original_owner_user_id'])
                    ? (int) $origin['original_owner_user_id']
                    : (isset($origin['owner_user_id']) ? (int) $origin['owner_user_id'] : null);
                if ($originalOwnerId === null) {
                    $originalOwnerId = DB::table('user_media_assets')
                        ->where('tenant_id', $asset->tenant_id)
                        ->where('id', $sourceAssetId)
                        ->value('owner_user_id');
                }
                $lineageId = is_string($metadata['transfer_lineage_id'] ?? null)
                    && preg_match('/^[a-f0-9]{64}$/D', $metadata['transfer_lineage_id']) === 1
                    ? $metadata['transfer_lineage_id']
                    : hash('sha256', (string) $asset->tenant_id.'|user|'.$sourceAssetId);
                $actorId = isset($origin['operation_actor_user_id'])
                    ? (int) $origin['operation_actor_user_id']
                    : (isset($asset->uploaded_by_user_id) ? (int) $asset->uploaded_by_user_id : null);
                $operation = in_array($origin['operation'] ?? null, ['copy', 'move'], true)
                    ? $origin['operation']
                    : 'copy';

                $metadata['transfer_lineage_id'] = $lineageId;
                if ($originalOwnerId !== null) {
                    $metadata['transferred_from']['original_owner_user_id'] = $originalOwnerId;
                    $metadata['transferred_from']['owner_user_id'] ??= $originalOwnerId;
                }
                DB::table('site_media_assets')->where('id', $asset->id)->update([
                    'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);

                DB::table('media_asset_transfer_lineages')->insertOrIgnore([
                    'tenant_id' => $asset->tenant_id,
                    'lineage_id' => $lineageId,
                    'source_library' => 'user',
                    'source_asset_id' => $sourceAssetId,
                    'source_owner_user_id' => $originalOwnerId,
                    'destination_library' => 'site',
                    'destination_asset_id' => (int) $asset->id,
                    'destination_owner_user_id' => null,
                    'original_owner_user_id' => $originalOwnerId,
                    'operation_actor_user_id' => $actorId,
                    'operation' => $operation,
                    'request_id' => null,
                    'created_at' => $asset->created_at ?? now(),
                    'updated_at' => now(),
                ]);
            }
        });

        DB::table('user_media_assets')->orderBy('id')->chunkById(500, function ($assets): void {
            foreach ($assets as $asset) {
                $metadata = $this->decodeMetadata($asset->metadata);
                $origin = is_array($metadata['transferred_from'] ?? null) ? $metadata['transferred_from'] : [];
                if (($origin['library'] ?? null) !== 'site' || ! isset($origin['asset_id'])) {
                    continue;
                }

                $sourceAssetId = (int) $origin['asset_id'];
                $sourceSiteMetadata = DB::table('site_media_assets')
                    ->where('tenant_id', $asset->tenant_id)
                    ->where('id', $sourceAssetId)
                    ->value('metadata');
                $sourceSite = $this->decodeMetadata($sourceSiteMetadata);
                $sourceSiteOrigin = is_array($sourceSite['transferred_from'] ?? null) ? $sourceSite['transferred_from'] : [];

                $originalOwnerId = isset($origin['original_owner_user_id'])
                    ? (int) $origin['original_owner_user_id']
                    : (isset($sourceSiteOrigin['original_owner_user_id'])
                        ? (int) $sourceSiteOrigin['original_owner_user_id']
                        : (isset($sourceSiteOrigin['owner_user_id']) ? (int) $sourceSiteOrigin['owner_user_id'] : null));
                if ($originalOwnerId === null
                    && ($sourceSiteOrigin['library'] ?? null) === 'user'
                    && isset($sourceSiteOrigin['asset_id'])) {
                    $originalOwnerId = DB::table('user_media_assets')
                        ->where('tenant_id', $asset->tenant_id)
                        ->where('id', (int) $sourceSiteOrigin['asset_id'])
                        ->value('owner_user_id');
                }

                $lineageId = is_string($metadata['transfer_lineage_id'] ?? null)
                    && preg_match('/^[a-f0-9]{64}$/D', $metadata['transfer_lineage_id']) === 1
                    ? $metadata['transfer_lineage_id']
                    : (is_string($sourceSite['transfer_lineage_id'] ?? null)
                        ? $sourceSite['transfer_lineage_id']
                        : (isset($sourceSiteOrigin['asset_id']) && ($sourceSiteOrigin['library'] ?? null) === 'user'
                            ? hash('sha256', (string) $asset->tenant_id.'|user|'.(int) $sourceSiteOrigin['asset_id'])
                            : hash('sha256', (string) $asset->tenant_id.'|site|'.$sourceAssetId)));

                $actorId = isset($origin['operation_actor_user_id'])
                    ? (int) $origin['operation_actor_user_id']
                    : (int) $asset->owner_user_id;
                $operation = in_array($origin['operation'] ?? null, ['copy', 'move'], true)
                    ? $origin['operation']
                    : 'copy';

                $metadata['transfer_lineage_id'] = $lineageId;
                if ($originalOwnerId !== null) {
                    $metadata['transferred_from']['original_owner_user_id'] = $originalOwnerId;
                }
                DB::table('user_media_assets')->where('id', $asset->id)->update([
                    'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);

                DB::table('media_asset_transfer_lineages')->insertOrIgnore([
                    'tenant_id' => $asset->tenant_id,
                    'lineage_id' => $lineageId,
                    'source_library' => 'site',
                    'source_asset_id' => $sourceAssetId,
                    'source_owner_user_id' => $originalOwnerId,
                    'destination_library' => 'user',
                    'destination_asset_id' => (int) $asset->id,
                    'destination_owner_user_id' => (int) $asset->owner_user_id,
                    'original_owner_user_id' => $originalOwnerId,
                    'operation_actor_user_id' => $actorId,
                    'operation' => $operation,
                    'request_id' => null,
                    'created_at' => $asset->created_at ?? now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }

    /** @return array<string, mixed> */
    private function decodeMetadata(mixed $metadata): array
    {
        if (is_array($metadata)) {
            return $metadata;
        }

        if (! is_string($metadata) || trim($metadata) === '') {
            return [];
        }

        $decoded = json_decode($metadata, true);

        return is_array($decoded) ? $decoded : [];
    }
};
