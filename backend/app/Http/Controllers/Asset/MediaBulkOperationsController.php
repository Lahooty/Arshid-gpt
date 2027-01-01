<?php

declare(strict_types=1);

namespace App\Http\Controllers\Asset;

use App\Jobs\PurgeMediaAsset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaAsset;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaUsage;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaAsset;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\Authorization\AuthorizationService;
use Throwable;

final class MediaBulkOperationsController extends AbstractMediaLibraryController
{
    public function bulkPurge(
        Request $request,
        string $library,
        CurrentAccount $accounts,
        AuthorizationService $authorization,
    ): JsonResponse {
        $userId = $this->identity($request, $accounts);
        $library = $this->library($library);
        $data = $request->validate([
            'asset_ids' => ['required', 'array', 'min:1', 'max:100'],
            'asset_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'source_owner_user_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $authorizationContext = $request->attributes->get('authorization_context', []);
        $results = [];
        $reportableByOwner = [];

        foreach ($data['asset_ids'] as $rawId) {
            $assetId = (int) $rawId;

            try {
                $result = DB::transaction(function () use ($library, $userId, $assetId, $request, $authorization, $authorizationContext): array {

                    if ($library === 'user') {
                        $asset = UserMediaAsset::query()

                            ->withTrashed()
                            ->lockForUpdate()
                            ->find($assetId);

                        if ($asset === null) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => null, 'status' => 'failed', 'code' => 'ASSET_NOT_FOUND'];
                        }
                        $ownerId = (int) $asset->getAttribute('owner_user_id');

                        if (! DB::table('users')->where('id', $ownerId)->where('status', 'active')->whereNull('deleted_at')->exists()) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => null, 'status' => 'failed', 'code' => 'OWNER_INACTIVE'];
                        }

                        if ($ownerId !== $userId
                            && (! is_array($authorizationContext)
                                || ! $authorization->allowsForContext($userId, 'user_media.assets.view_all', $authorizationContext))) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => null, 'status' => 'failed', 'code' => 'MEDIA_PERMISSION_DENIED'];
                        }
                        DB::table('users')->where('id', $ownerId)->lockForUpdate()->first();
                    } else {
                        $ownerId = $userId;
                        $asset = SiteMediaAsset::query()

                            ->withTrashed()
                            ->lockForUpdate()
                            ->find($assetId);

                        if ($asset === null) {

                            return ['asset_id' => $assetId, 'status' => 'failed', 'code' => 'ASSET_NOT_FOUND'];
                        }
                    }

                    if (($asset->metadata['is_system'] ?? false) === true) {

                        return ['asset_id' => $assetId, 'source_owner_user_id' => $library === 'user' ? $ownerId : null, 'status' => 'failed', 'code' => 'ASSET_SYSTEM_PROTECTED'];
                    }

                    $hasReferences = $library === 'user'
                        ? DB::table('users')->where('id', $ownerId)->where('avatar_asset_id', $assetId)->exists()
                            || DB::table('user_media_watermark_presets')->where('owner_user_id', $ownerId)->where('logo_asset_id', $assetId)->lockForUpdate()->exists()
                        : SiteMediaUsage::query()->where('asset_id', $assetId)->lockForUpdate()->exists()
                            || DB::table('site_media_watermark_presets')->where('logo_asset_id', $assetId)->lockForUpdate()->exists();

                    if ($hasReferences) {

                        return ['asset_id' => $assetId, 'source_owner_user_id' => $library === 'user' ? $ownerId : null, 'status' => 'failed', 'code' => 'ASSET_PURGE_BLOCKED'];
                    }

                    if (! $asset->trashed()) {
                        $asset->delete();
                    }

                    $metadata = [
                        'source_asset_id' => $assetId,
                        'original_owner_user_id' => $library === 'user' ? $ownerId : null,
                        'operation_actor_user_id' => $userId,
                        'bypass_retention' => true,
                        'batch' => true,
                    ];

                    if ($library === 'user') {
                        DB::table('user_media_audit_events')->insert([
                            'actor_user_id' => $userId,
                            'owner_user_id' => $ownerId,
                            'asset_id' => $assetId,
                            'action' => 'asset.purge_requested',
                            'request_id' => $request->attributes->get('request_id'),
                            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                            'created_at' => now(),
                        ]);
                    } else {
                        $this->recordAudit('site', $userId, $assetId, null, 'asset.purge_requested', $request, $metadata);
                    }

                    DB::afterCommit(static function () use ($library, $ownerId, $assetId, $request, $userId): void {
                        PurgeMediaAsset::dispatch(
                            $library,
                            $ownerId,
                            $assetId,
                            $request->attributes->get('request_id'),
                            $userId,
                            true,
                        );
                    });

                    return [
                        'asset_id' => $assetId,
                        'source_owner_user_id' => $library === 'user' ? $ownerId : null,
                        'status' => 'queued',
                        'code' => null,
                    ];
                });
            } catch (Throwable $exception) {
                Log::warning('Bulk permanent media deletion failed.', [
                    'request_id' => $request->attributes->get('request_id'),
                    'library' => $library,
                    'asset_id' => $assetId,
                    'actor_user_id' => $userId,
                    'exception' => $exception::class,
                ]);
                $result = ['asset_id' => $assetId, 'source_owner_user_id' => null, 'status' => 'failed', 'code' => 'MEDIA_PURGE_FAILED'];
            }

            $results[] = $result;

            $reportOwnerId = $result['source_owner_user_id'] ?? null;

            if ($library === 'user' && is_int($reportOwnerId)) {
                $reportableByOwner[$reportOwnerId][] = $result;
            }
        }

        $queued = count(array_filter($results, static fn (array $item): bool => $item['status'] === 'queued'));
        $failed = count($results) - $queued;

        foreach ($reportableByOwner as $ownerId => $ownerResults) {
            $ownerQueued = count(array_filter($ownerResults, static fn (array $item): bool => $item['status'] === 'queued'));
            $this->recordUserMediaBulkReport((int) $ownerId, $userId, 'hard_delete', $ownerResults, [
                'requested' => count($ownerResults),
                'queued' => $ownerQueued,
                'failed' => count($ownerResults) - $ownerQueued,
            ], $request);
        }

        return response()->json([
            'operation' => 'hard_delete',
            'summary' => ['requested' => count($results), 'queued' => $queued, 'failed' => $failed],
            'results' => $results,
        ], $failed > 0 ? 207 : 202);
    }

    public function bulkDelete(
        Request $request,
        string $library,
        CurrentAccount $accounts,
        AuthorizationService $authorization,
    ): JsonResponse {

        return $this->bulkOperation($request, $library, $accounts, $authorization, 'delete');
    }

    public function bulkRestore(
        Request $request,
        string $library,
        CurrentAccount $accounts,
        AuthorizationService $authorization,
    ): JsonResponse {

        return $this->bulkOperation($request, $library, $accounts, $authorization, 'restore');
    }

    public function bulkMove(
        Request $request,
        string $library,
        CurrentAccount $accounts,
        AuthorizationService $authorization,
    ): JsonResponse {

        return $this->bulkOperation($request, $library, $accounts, $authorization, 'move');
    }
}
