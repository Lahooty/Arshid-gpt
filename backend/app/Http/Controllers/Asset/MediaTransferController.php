<?php

declare(strict_types=1);

namespace App\Http\Controllers\Asset;

use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Asset\Application\Services\TransferSiteMediaAssetToUser;
use Modules\Asset\Application\Services\TransferUserMediaAssetToSite;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaAsset;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaAsset;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\Authorization\AuthorizationService;
use Throwable;

final class MediaTransferController extends AbstractMediaLibraryController
{
    public function transferToUser(
        Request $request,
        string $library,
        int|string $assetId,
        CurrentAccount $accounts,
        AuthorizationService $authorization,
        TransferSiteMediaAssetToUser $transfer,
    ): JsonResponse {
        $userId = $this->identity($request, $accounts);
        abort_unless($this->library($library) === 'site', 404);
        $authorizationContext = $request->attributes->get('authorization_context', []);

        if (! is_array($authorizationContext)
            || ! $authorization->allowsForContext($userId, 'user_media.assets.manage', $authorizationContext)) {

            return $this->failure('MEDIA_PERMISSION_DENIED', 'برای کتابخانه مقصد مجوز مدیریت رسانه ندارید.', 403);
        }

        $data = $request->validate([
            'operation' => ['required', 'in:copy,move'],
            'folder_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        if (($data['folder_id'] ?? null) !== null) {

            return $this->failure('USER_MEDIA_FOLDERS_DISABLED', 'کتابخانه شخصی پوشه‌بندی ندارد.', 422);
        }

        $source = SiteMediaAsset::query()->find((int) $assetId);

        if ($source === null) {

            return $this->failure('ASSET_NOT_FOUND', 'فایل موردنظر پیدا نشد.', 404);
        }

        // A persisted User -> Site lineage is the only authority for restoration ownership.
        $sourceLineage = DB::table('media_asset_transfer_lineages')

            ->where('destination_library', 'site')
            ->where('destination_asset_id', (int) $assetId)
            ->first();

        if ($sourceLineage !== null) {
            if ($sourceLineage->source_library !== 'user'
                || $sourceLineage->original_owner_user_id === null
                || (int) $sourceLineage->original_owner_user_id < 1) {

                return $this->failure('MEDIA_ORIGINAL_OWNER_UNKNOWN', 'سابقه مالکیت این فایل معتبر نیست؛ بازگردانی متوقف شد.', 409);
            }

            $destinationOwnerId = (int) $sourceLineage->original_owner_user_id;
            $canRestoreOriginal = $authorization->allowsForContext($userId,
                'user_media.assets.restore_original_owner',
                $authorizationContext,
            );

            if ($destinationOwnerId !== $userId) {
                $canRestoreOriginal = $canRestoreOriginal && $authorization->allowsForContext($userId,
                    'user_media.assets.view_all',
                    $authorizationContext,
                );
            }

            if (! $canRestoreOriginal) {

                return $this->failure('MEDIA_PERMISSION_DENIED', 'برای بازگرداندن فایل به گالری مالک اولیه مجوز مستقل ندارید.', 403);
            }
        } else {
            $sourceMetadata = is_array($source->metadata) ? $source->metadata : [];
            $sourceOrigin = is_array($sourceMetadata['transferred_from'] ?? null)
                ? $sourceMetadata['transferred_from']
                : [];

            if (($sourceOrigin['library'] ?? null) === 'user') {

                return $this->failure('MEDIA_ORIGINAL_OWNER_UNKNOWN', 'ادعای انتقال از گالری شخصی بدون سابقه معتبر قابل پذیرش نیست.', 409);
            }

            if ((int) ($source->uploaded_by_user_id ?? 0) !== $userId) {

                return $this->failure('MEDIA_ORIGINAL_OWNER_UNKNOWN', 'فقط بارگذار اصلی می‌تواند فایل Native Site را به گالری شخصی خود وارد کند.', 409);
            }

            if (! $authorization->allowsForContext($userId,
                'user_media.assets.import_site_asset',
                $authorizationContext,
            )) {

                return $this->failure('MEDIA_PERMISSION_DENIED', 'برای واردکردن فایل Native Site به گالری شخصی مجوز مستقل ندارید.', 403);
            }

            // Native Site import creates a personal copy owned by the actor, not a restored original.
            $destinationOwnerId = $userId;
        }

        try {
            $result = $transfer->execute(
                $userId,
                $destinationOwnerId,
                (int) $assetId,
                null,
                (string) $data['operation'],
                $request->attributes->get('request_id'));
        } catch (DomainException $exception) {

            return $this->failure('MEDIA_TRANSFER_NOT_ALLOWED', $exception->getMessage(), 409);
        }

        return response()->json([
            'message' => 'فایل با موفقیت به کتابخانه شخصی منتقل شد.',
            'operation' => $result['operation'],
            'usage_count' => $result['usage_count'],
            'destination_owner_user_id' => $destinationOwnerId,
            'asset' => $this->assetPayload($result['asset'], 'user'),
        ]);
    }

    public function transferToSite(
        Request $request,
        string $library,
        int|string $assetId,
        CurrentAccount $accounts,
        AuthorizationService $authorization,
        TransferUserMediaAssetToSite $transfer,
    ): JsonResponse {
        $userId = $this->identity($request, $accounts);
        abort_unless($this->library($library) === 'user', 404);
        $authorizationContext = $request->attributes->get('authorization_context', []);

        if (! is_array($authorizationContext)
            || ! $authorization->allowsForContext($userId, 'site_media.assets.manage', $authorizationContext)) {

            return $this->failure('MEDIA_PERMISSION_DENIED', 'برای کتابخانه مقصد مجوز مدیریت رسانه ندارید.', 403);
        }

        $data = $request->validate([
            'operation' => ['required', 'in:copy,move'],
            'folder_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'source_owner_user_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $source = UserMediaAsset::query()->find((int) $assetId);

        if ($source === null) {

            return $this->failure('ASSET_NOT_FOUND', 'فایل موردنظر پیدا نشد.', 404);
        }
        $sourceOwnerId = (int) $source->owner_user_id;

        if (isset($data['source_owner_user_id']) && (int) $data['source_owner_user_id'] !== $sourceOwnerId) {

            return $this->failure('SOURCE_OWNER_MISMATCH', 'مالک فایل با مالک اعلام‌شده مطابقت ندارد.', 422);
        }

        if ($sourceOwnerId !== $userId
            && ! $authorization->allowsForContext($userId, 'user_media.assets.view_all', $authorizationContext)) {

            return $this->failure('MEDIA_PERMISSION_DENIED', 'برای مشاهده گالری این کاربر مجوز ندارید.', 403);
        }

        try {
            $result = $transfer->execute(
                $userId,
                $sourceOwnerId,
                (int) $assetId,
                isset($data['folder_id']) ? (int) $data['folder_id'] : null,
                (string) $data['operation'],
                $request->attributes->get('request_id'));
        } catch (DomainException $exception) {

            return $this->failure('MEDIA_TRANSFER_NOT_ALLOWED', $exception->getMessage(), 409);
        }

        return response()->json([
            'message' => 'فایل با موفقیت به کتابخانه سایت منتقل شد.',
            'operation' => $result['operation'],
            'usage_count' => $result['usage_count'],
            'source_owner_user_id' => $sourceOwnerId,
            'asset' => $this->assetPayload($result['asset'], 'site'),
        ]);
    }

    public function bulkTransferToSite(
        Request $request,
        string $library,
        CurrentAccount $accounts,
        AuthorizationService $authorization,
        TransferUserMediaAssetToSite $transfer,
    ): JsonResponse {
        $userId = $this->identity($request, $accounts);
        abort_unless($this->library($library) === 'user', 404);

        $authorizationContext = $request->attributes->get('authorization_context', []);

        if (! is_array($authorizationContext)
            || ! $authorization->allowsForContext($userId, 'site_media.assets.manage', $authorizationContext)) {

            return $this->failure('MEDIA_PERMISSION_DENIED', 'برای کتابخانه مقصد مجوز مدیریت رسانه ندارید.', 403);
        }

        $data = $request->validate([
            'asset_ids' => ['required', 'array', 'min:1', 'max:100'],
            'asset_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'operation' => ['required', 'in:copy,move'],
            'folder_id' => ['present', 'nullable', 'integer', 'min:1'],
            'source_owner_user_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $folderId = $data['folder_id'] === null ? null : (int) $data['folder_id'];

        if ($folderId !== null && ! $this->folder('site', $userId, $folderId)) {

            return $this->failure('FOLDER_NOT_FOUND', 'پوشه مقصد پیدا نشد.', 404);
        }

        $results = [];
        $reportableByOwner = [];

        foreach ($data['asset_ids'] as $rawId) {
            $assetId = (int) $rawId;
            $source = UserMediaAsset::query()->find($assetId);

            if ($source === null) {
                $results[] = [
                    'asset_id' => $assetId,
                    'source_owner_user_id' => null,
                    'status' => 'failed',
                    'operation' => (string) $data['operation'],
                    'code' => 'ASSET_NOT_FOUND',
                ];

                continue;
            }

            $sourceOwnerId = (int) $source->owner_user_id;

            if (! DB::table('users')->where('id', $sourceOwnerId)->where('status', 'active')->whereNull('deleted_at')->exists()) {
                $item = [
                    'asset_id' => $assetId,
                    'source_owner_user_id' => null,
                    'status' => 'failed',
                    'operation' => (string) $data['operation'],
                    'code' => 'OWNER_INACTIVE',
                ];
                $results[] = $item;

                continue;
            }

            if ($sourceOwnerId !== $userId
                && ! $authorization->allowsForContext($userId, 'user_media.assets.view_all', $authorizationContext)) {
                $results[] = [
                    'asset_id' => $assetId,
                    'source_owner_user_id' => null,
                    'status' => 'failed',
                    'operation' => (string) $data['operation'],
                    'code' => 'MEDIA_PERMISSION_DENIED',
                ];

                continue;
            }

            try {
                $result = $transfer->execute(
                    $userId,
                    $sourceOwnerId,
                    $assetId,
                    $folderId,
                    (string) $data['operation'],
                    (string) $request->attributes->get('request_id', ''),
                    false,
                );
                $item = [
                    'asset_id' => $assetId,
                    'destination_asset_id' => (int) $result['asset']->id,
                    'destination_folder_id' => $folderId,
                    'source_owner_user_id' => $sourceOwnerId,
                    'status' => 'success',
                    'operation' => $result['operation'],
                    'code' => null,
                ];
            } catch (DomainException $exception) {
                $item = [
                    'asset_id' => $assetId,
                    'source_owner_user_id' => $sourceOwnerId,
                    'status' => 'failed',
                    'operation' => (string) $data['operation'],
                    'code' => 'MEDIA_TRANSFER_NOT_ALLOWED',
                ];
            } catch (Throwable $exception) {
                Log::warning('Bulk user media transfer failed.', [
                    'request_id' => $request->attributes->get('request_id'),
                    'actor_user_id' => $userId,
                    'source_owner_user_id' => $sourceOwnerId,
                    'asset_id' => $assetId,
                    'exception' => $exception::class,
                ]);
                $item = [
                    'asset_id' => $assetId,
                    'source_owner_user_id' => $sourceOwnerId,
                    'status' => 'failed',
                    'operation' => (string) $data['operation'],
                    'code' => 'MEDIA_OPERATION_FAILED',
                ];
            }
            $results[] = $item;
            $reportableByOwner[$sourceOwnerId][] = $item;
        }

        foreach ($reportableByOwner as $ownerId => $ownerResults) {
            $succeeded = count(array_filter($ownerResults, static fn (array $item): bool => $item['status'] === 'success'));
            $failed = count($ownerResults) - $succeeded;
            $this->recordUserMediaBulkReport((int) $ownerId, $userId, 'transfer_to_site_'.$data['operation'], $ownerResults, [
                'requested' => count($ownerResults),
                'succeeded' => $succeeded,
                'failed' => $failed,
            ], $request);
        }

        $succeeded = count(array_filter($results, static fn (array $item): bool => $item['status'] === 'success'));
        $failed = count($results) - $succeeded;

        return response()->json([
            'operation' => 'transfer_to_site',
            'requested_operation' => $data['operation'],
            'summary' => ['requested' => count($results), 'succeeded' => $succeeded, 'failed' => $failed],
            'results' => $results,
        ], $failed > 0 ? 207 : 200);
    }

    public function bulkTransferToUser(
        Request $request,
        string $library,
        CurrentAccount $accounts,
        AuthorizationService $authorization,
        TransferSiteMediaAssetToUser $transfer,
    ): JsonResponse {
        $userId = $this->identity($request, $accounts);
        abort_unless($this->library($library) === 'site', 404);

        $authorizationContext = $request->attributes->get('authorization_context', []);

        if (! is_array($authorizationContext)
            || ! $authorization->allowsForContext($userId, 'user_media.assets.manage', $authorizationContext)) {

            return $this->failure('MEDIA_PERMISSION_DENIED', 'برای کتابخانه مقصد مجوز مدیریت رسانه ندارید.', 403);
        }

        $data = $request->validate([
            'asset_ids' => ['required', 'array', 'min:1', 'max:100'],
            'asset_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'operation' => ['required', 'in:copy,move'],
        ]);

        $results = [];
        $reportableByOwner = [];

        foreach ($data['asset_ids'] as $rawId) {
            $assetId = (int) $rawId;
            $source = SiteMediaAsset::query()->find($assetId);

            if ($source === null) {
                $results[] = [
                    'asset_id' => $assetId,
                    'destination_owner_user_id' => null,
                    'status' => 'failed',
                    'operation' => (string) $data['operation'],
                    'code' => 'ASSET_NOT_FOUND',
                ];

                continue;
            }

            $lineage = DB::table('media_asset_transfer_lineages')

                ->where('destination_library', 'site')
                ->where('destination_asset_id', $assetId)
                ->first();

            if ($lineage !== null) {

                if ($lineage->source_library !== 'user'
                    || $lineage->original_owner_user_id === null
                    || (int) $lineage->original_owner_user_id < 1) {
                    $results[] = [
                        'asset_id' => $assetId,
                        'destination_owner_user_id' => null,
                        'status' => 'failed',
                        'operation' => (string) $data['operation'],
                        'code' => 'MEDIA_ORIGINAL_OWNER_UNKNOWN',
                    ];

                    continue;
                }

                $destinationOwnerId = (int) $lineage->original_owner_user_id;
                $canRestoreOriginal = $authorization->allowsForContext($userId,
                    'user_media.assets.restore_original_owner',
                    $authorizationContext,
                );

                if ($destinationOwnerId !== $userId) {
                    $canRestoreOriginal = $canRestoreOriginal && $authorization->allowsForContext($userId,
                        'user_media.assets.view_all',
                        $authorizationContext,
                    );
                }

                if (! $canRestoreOriginal) {
                    $results[] = [
                        'asset_id' => $assetId,
                        'destination_owner_user_id' => $destinationOwnerId,
                        'status' => 'failed',
                        'operation' => (string) $data['operation'],
                        'code' => 'MEDIA_PERMISSION_DENIED',
                    ];

                    continue;
                }
            } else {
                $metadata = is_array($source->metadata) ? $source->metadata : [];
                $origin = is_array($metadata['transferred_from'] ?? null) ? $metadata['transferred_from'] : [];

                if (($origin['library'] ?? null) === 'user') {
                    $results[] = [
                        'asset_id' => $assetId,
                        'destination_owner_user_id' => null,
                        'status' => 'failed',
                        'operation' => (string) $data['operation'],
                        'code' => 'MEDIA_ORIGINAL_OWNER_UNKNOWN',
                    ];

                    continue;
                }

                if ((int) ($source->uploaded_by_user_id ?? 0) !== $userId
                    || ! $authorization->allowsForContext($userId,
                        'user_media.assets.import_site_asset',
                        $authorizationContext,
                    )) {
                    $results[] = [
                        'asset_id' => $assetId,
                        'destination_owner_user_id' => null,
                        'status' => 'failed',
                        'operation' => (string) $data['operation'],
                        'code' => 'MEDIA_PERMISSION_DENIED',
                    ];

                    continue;
                }

                $destinationOwnerId = $userId;
            }

            try {
                $result = $transfer->execute(
                    $userId,
                    $destinationOwnerId,
                    $assetId,
                    null,
                    (string) $data['operation'],
                    (string) $request->attributes->get('request_id', ''),
                );
                $item = [
                    'asset_id' => $assetId,
                    'destination_asset_id' => (int) $result['asset']->id,
                    'destination_owner_user_id' => $destinationOwnerId,
                    'status' => 'success',
                    'operation' => $result['operation'],
                    'code' => null,
                ];
            } catch (DomainException $exception) {
                $item = [
                    'asset_id' => $assetId,
                    'destination_owner_user_id' => $destinationOwnerId,
                    'status' => 'failed',
                    'operation' => (string) $data['operation'],
                    'code' => 'MEDIA_TRANSFER_NOT_ALLOWED',
                    'message' => $exception->getMessage(),
                ];
            } catch (Throwable $exception) {
                Log::warning('Bulk Site Media return to User failed.', [
                    'request_id' => $request->attributes->get('request_id'),
                    'actor_user_id' => $userId,
                    'destination_owner_user_id' => $destinationOwnerId,
                    'asset_id' => $assetId,
                    'exception' => $exception::class,
                ]);
                $item = [
                    'asset_id' => $assetId,
                    'destination_owner_user_id' => $destinationOwnerId,
                    'status' => 'failed',
                    'operation' => (string) $data['operation'],
                    'code' => 'MEDIA_OPERATION_FAILED',
                ];
            }

            $results[] = $item;
            $reportableByOwner[$destinationOwnerId][] = $item;
        }

        foreach ($reportableByOwner as $ownerId => $ownerResults) {
            $succeeded = count(array_filter($ownerResults, static fn (array $item): bool => $item['status'] === 'success'));
            $failed = count($ownerResults) - $succeeded;
            $this->recordUserMediaBulkReport((int) $ownerId, $userId, 'transfer_from_site_'.$data['operation'], $ownerResults, [
                'requested' => count($ownerResults),
                'succeeded' => $succeeded,
                'failed' => $failed,
            ], $request);
        }

        $succeeded = count(array_filter($results, static fn (array $item): bool => $item['status'] === 'success'));
        $failed = count($results) - $succeeded;

        return response()->json([
            'operation' => 'transfer_to_user',
            'requested_operation' => $data['operation'],
            'summary' => ['requested' => count($results), 'succeeded' => $succeeded, 'failed' => $failed],
            'results' => $results,
        ], $failed > 0 ? 207 : 200);
    }
}
