<?php

declare(strict_types=1);

namespace App\Http\Controllers\Asset;

use App\Http\Controllers\Controller;
use App\Infrastructure\EventBus\EventBus;
use App\Jobs\PurgeMediaAsset;
use DomainException;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Modules\Asset\Application\Services\ConvertMediaFile;
use Modules\Asset\Application\Services\DeleteMediaAssetVersion;
use Modules\Asset\Application\Services\GenerateMediaDerivatives;
use Modules\Asset\Application\Services\MediaCropRatioPolicy;
use Modules\Asset\Application\Services\MediaProcessingPolicyResolver;
use Modules\Asset\Application\Services\MediaUsageAltService;
use Modules\Asset\Application\Services\TransferSiteMediaAssetToUser;
use Modules\Asset\Application\Services\TransferUserMediaAssetToSite;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaAsset;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaFolder;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaUsage;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaAsset;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaFolder;
use Modules\Asset\Integration\Events\UserMediaBulkOperationCompleted;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\Authorization\AuthorizationService;
use Modules\MalwareScan\Application\MalwareScanService;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

abstract class AbstractMediaLibraryController extends Controller
{
    protected const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/bmp', 'image/gif'];

    protected const DEFAULT_DERIVATIVE_VARIANTS = [
        'full' => ['enabled' => true, 'width' => 2400, 'height' => 2400, 'quality' => 88],
        'medium' => ['enabled' => true, 'width' => 960, 'height' => 960, 'quality' => 82],
        'small' => ['enabled' => true, 'width' => 480, 'height' => 480, 'quality' => 78],
        'thumbnail_grid' => ['enabled' => true, 'width' => 320, 'height' => 320],
        'thumbnail_list' => ['enabled' => true, 'width' => 96, 'height' => 96],
    ];

    protected const MIME_EXTENSIONS = [
        'image/jpeg' => 'webp',
        'image/png' => 'webp',
        'image/webp' => 'webp',
        'image/bmp' => 'webp',
        'image/gif' => 'webp',
        'application/pdf' => 'pdf',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
        'application/zip' => 'zip',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'audio/mpeg' => 'mp3',
        'audio/wav' => 'wav',
        'audio/x-wav' => 'wav',
        'audio/ogg' => 'ogg',
        'font/woff' => 'woff',
        'font/woff2' => 'woff2',
        'application/font-woff' => 'woff',
        'application/font-woff2' => 'woff2',
        'font/ttf' => 'ttf',
        'font/otf' => 'otf',
        'application/x-font-ttf' => 'ttf',
        'application/vnd.ms-opentype' => 'otf',
    ];











    protected function mediaOwners(Request $request, string $library): JsonResponse
    {
        $filters = $request->validate(['q' => ['sometimes', 'string', 'min:1', 'max:160']]);
        $ownersQuery = $library === 'site'
            ? DB::table('site_media_assets as a')
                ->leftJoin('media_asset_transfer_lineages as l', static function ($join): void {
                    $join->on('l.destination_asset_id', '=', 'a.id')
                        ->where('l.destination_library', '=', 'site');
                })

                ->where('a.processing_status', '<>', 'transfer_pending')
                ->whereNull('a.deleted_at')
                ->selectRaw('COALESCE(l.original_owner_user_id, a.uploaded_by_user_id)')
            : DB::table('user_media_assets as a')

                ->where('a.processing_status', '<>', 'transfer_pending')
                ->whereNull('a.deleted_at')
                ->select('a.owner_user_id');

        $owners = DB::table('users as u')->where('u.status', 'active')->whereNull('u.deleted_at')->whereIn('u.id', $ownersQuery)
            ->when(isset($filters['q']) && trim($filters['q']) !== '', static function ($query) use ($filters): void {
                $term = '%'.addcslashes(trim($filters['q']), '%_\\\\').'%';
                $query->where(static function ($search) use ($term, $filters): void {
                    $search->where('u.name', 'like', $term)
                        ->orWhere('u.username', 'like', $term);
                    if (ctype_digit(trim($filters['q']))) {
                        $search->orWhere('u.id', (int) trim($filters['q']));
                    }
                });
            })
            ->select(['u.id', 'u.name', 'u.username'])
            ->distinct()
            ->orderBy('u.name')
            ->limit(20)
            ->get()
            ->map(static fn (object $owner): array => [
                'id' => (int) $owner->id,
                'name' => (string) $owner->name,
                'username' => $owner->username === null ? null : (string) $owner->username,
            ]);

        return response()->json(['owners' => $owners]);
    }














    /**
     * @param array<int, array<string, mixed>> $results
     * @param array<string, int> $summary
     */
    protected function recordUserMediaBulkReport(
        int $ownerId,
        int $actorId,
        string $operation,
        array $results,
        array $summary,
        Request $request,
    ): void {
        DB::transaction(function () use ($ownerId, $actorId, $operation, $results, $summary, $request): void {
            $requestId = $request->attributes->get('request_id');
            $metadata = [
                'original_owner_user_id' => $ownerId,
                'operation_actor_user_id' => $actorId,
                'operation' => $operation,
                'batch_id' => $requestId,
                'summary' => $summary,
                'results' => $results,
            ];

            DB::table('user_media_audit_events')->insert([
                'actor_user_id' => $actorId,
                'owner_user_id' => $ownerId,
                'asset_id' => null,
                'action' => 'asset.bulk_operation_completed',
                'request_id' => $requestId,
                'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            app(EventBus::class)->publish(new UserMediaBulkOperationCompleted(
                originalOwnerUserId: $ownerId,
                operationActorUserId: $actorId,
                operation: $operation,
                summary: $summary,
                results: $results,
                requestId: is_string($requestId) ? $requestId : null,
                occurredAt: now()->toDateTimeImmutable(),
            ));
        });
    }

    protected function bulkOperation(
        Request $request,
        string $library,
        CurrentAccount $accounts,
        AuthorizationService $authorization,
        string $operation,
    ): JsonResponse {
        $userId = $this->identity($request, $accounts);
        $library = $this->library($library);

        if ($library === 'user' && $operation === 'move') {

            return $this->failure('USER_MEDIA_FOLDERS_DISABLED', 'کتابخانه شخصی پوشه‌بندی ندارد.', 422);
        }

        $rules = [
            'asset_ids' => ['required', 'array', 'min:1', 'max:100'],
            'asset_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ];

        if ($operation === 'move') {
            $rules['folder_id'] = ['present', 'nullable', 'integer', 'min:1'];
        }
        $data = $request->validate($rules);
        $folderId = $data['folder_id'] ?? null;

        if ($operation === 'move' && $folderId !== null && ! $this->folder('site', $userId, (int) $folderId)) {

            return $this->failure('FOLDER_NOT_FOUND', 'پوشه مقصد پیدا نشد.', 404);
        }

        $authorizationContext = $request->attributes->get('authorization_context', []);
        $results = [];

        foreach ($data['asset_ids'] as $rawId) {
            $assetId = (int) $rawId;

            try {
                $result = DB::transaction(function () use (
                    $library,
                    $userId,
                    $assetId,
                    $operation,
                    $folderId,
                    $request,
                    $authorization,
                    $authorizationContext,
                ): array {

                    if ($library === 'user') {
                        $query = UserMediaAsset::query();

                        if (in_array($operation, ['delete', 'restore'], true)) {
                            $query->withTrashed();
                        }
                        $asset = $query->lockForUpdate()->find($assetId);

                        if ($asset === null) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => null, 'status' => 'failed', 'code' => 'ASSET_NOT_FOUND'];
                        }

                        $ownerId = (int) $asset->getAttribute('owner_user_id');

                        $canViewAll = is_array($authorizationContext)
                            && $authorization->allowsForContext($userId, 'user_media.assets.view_all', $authorizationContext);

                        if ($ownerId !== $userId && ! $canViewAll) {
                            // Restore must not disclose whether another user's trashed asset exists.
                            $code = $operation === 'restore' ? 'ASSET_NOT_FOUND' : 'MEDIA_PERMISSION_DENIED';

                            return ['asset_id' => $assetId, 'source_owner_user_id' => null, 'status' => 'failed', 'code' => $code];
                        }

                        if (! DB::table('users')->where('id', $ownerId)->where('status', 'active')->whereNull('deleted_at')->exists()) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => null, 'status' => 'failed', 'code' => 'OWNER_INACTIVE'];
                        }
                        DB::table('users')->where('id', $ownerId)->lockForUpdate()->first();
                    } else {
                        $ownerId = $userId;
                        $query = SiteMediaAsset::query();

                        if (in_array($operation, ['delete', 'restore'], true)) {
                            $query->withTrashed();
                        }
                        $asset = $query->lockForUpdate()->find($assetId);

                        if ($asset === null) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => null, 'status' => 'failed', 'code' => 'ASSET_NOT_FOUND'];
                        }
                    }

                    $ownerResultId = $library === 'user' ? $ownerId : null;

                    if (($asset->metadata['is_system'] ?? false) === true) {

                        return ['asset_id' => $assetId, 'source_owner_user_id' => $ownerResultId, 'status' => 'failed', 'code' => 'ASSET_SYSTEM_PROTECTED'];
                    }

                    if ($operation === 'delete') {

                        if ($asset->trashed()) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => $ownerResultId, 'status' => 'skipped', 'code' => 'ASSET_ALREADY_DELETED'];
                        }

                        $avatarInUse = $library === 'user'
                            && DB::table('users')->where('id', $ownerId)->where('avatar_asset_id', $assetId)->exists();
                        $otherReferences = $library === 'user'
                            ? DB::table('user_media_watermark_presets')->where('owner_user_id', $ownerId)->where('logo_asset_id', $assetId)->lockForUpdate()->exists()
                            : SiteMediaUsage::query()->where('asset_id', $assetId)->lockForUpdate()->exists()
                                || DB::table('site_media_watermark_presets')->where('logo_asset_id', $assetId)->lockForUpdate()->exists();

                        if ($avatarInUse || $otherReferences) {

                            return [
                                'asset_id' => $assetId,
                                'source_owner_user_id' => $ownerResultId,
                                'status' => 'failed',
                                'code' => $avatarInUse ? 'AVATAR_IN_USE' : 'ASSET_IN_USE',
                            ];
                        }

                        $asset->delete();
                        $settings = $this->getOrCreateSettings($library, $ownerId);
                        $retentionDays = max(1, (int) ($settings->trash_retention_days ?? 30));
                        $purgeAt = $asset->deleted_at?->copy()->addDays($retentionDays) ?? now()->addDays($retentionDays);
                        DB::afterCommit(static function () use ($library, $ownerId, $assetId, $request, $userId, $purgeAt): void {
                            PurgeMediaAsset::dispatch(
                                $library,
                                $ownerId,
                                $assetId,
                                $request->attributes->get('request_id'),
                                $userId,
                            )->delay($purgeAt);
                        });

                        $this->recordAudit($library, $userId, $assetId, null, 'asset.deleted', $request, [
                            'source' => 'bulk',
                            'retention_days' => $retentionDays,
                            'purge_scheduled_at' => $purgeAt->toISOString(),
                        ], $library === 'user' ? $ownerId : null);
                    } elseif ($operation === 'restore') {
                        if (! $asset->trashed()) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => $ownerResultId, 'status' => 'skipped', 'code' => 'ASSET_NOT_DELETED'];
                        }

                        $restoreError = $this->restorableAssetError($library, $ownerId, $asset);

                        if ($restoreError !== null) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => $ownerResultId, 'status' => 'failed', 'code' => $restoreError];
                        }

                        if (! $asset->restore()) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => $ownerResultId, 'status' => 'failed', 'code' => 'ASSET_RESTORE_FAILED'];
                        }

                        $this->recordAudit($library, $userId, $assetId, null, 'asset.restored', $request, ['source' => 'bulk'], $library === 'user' ? $ownerId : null);
                    } else {
                        if ($asset->trashed()) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => null, 'status' => 'failed', 'code' => 'ASSET_NOT_ACTIVE'];
                        }
                        $asset->folder_id = $folderId;
                        $asset->save();
                        $this->recordAudit('site', $userId, $assetId, $folderId === null ? null : (int) $folderId, 'asset.moved', $request, [
                            'source' => 'bulk',
                            'folder_id' => $folderId,
                        ]);
                    }

                    return [
                        'asset_id' => $assetId,
                        'source_owner_user_id' => $ownerResultId,
                        'status' => 'success',
                        'code' => null,
                    ];
                });
            } catch (Throwable $exception) {
                Log::warning('Bulk media operation failed.', [
                    'request_id' => $request->attributes->get('request_id'),
                    'library' => $library,
                    'operation' => $operation,
                    'asset_id' => $assetId,
                    'exception' => $exception::class,
                ]);
                $result = ['asset_id' => $assetId, 'source_owner_user_id' => null, 'status' => 'failed', 'code' => 'MEDIA_OPERATION_FAILED'];
            }
            $results[] = $result;
        }

        if ($library === 'user' && in_array($operation, ['delete', 'restore'], true)) {
            $reportableByOwner = [];

            foreach ($results as $item) {
                $ownerId = $item['source_owner_user_id'] ?? null;

                if (is_int($ownerId) && ! in_array($item['code'] ?? null, ['MEDIA_PERMISSION_DENIED', 'OWNER_INACTIVE'], true)) {
                    $reportableByOwner[$ownerId][] = $item;
                }
            }

            foreach ($reportableByOwner as $ownerId => $ownerResults) {
                $succeeded = count(array_filter($ownerResults, static fn (array $item): bool => $item['status'] === 'success'));
                $failed = count(array_filter($ownerResults, static fn (array $item): bool => $item['status'] === 'failed'));
                $this->recordUserMediaBulkReport((int) $ownerId, $userId, $operation, $ownerResults, [
                    'requested' => count($ownerResults),
                    'succeeded' => $succeeded,
                    'failed' => $failed,
                    'skipped' => count($ownerResults) - $succeeded - $failed,
                ], $request);
            }
        }

        $succeeded = count(array_filter($results, static fn (array $item): bool => $item['status'] === 'success'));
        $failed = count(array_filter($results, static fn (array $item): bool => $item['status'] === 'failed'));

        return response()->json([
            'operation' => $operation,
            'summary' => [
                'requested' => count($results),
                'succeeded' => $succeeded,
                'failed' => $failed,
                'skipped' => count($results) - $succeeded - $failed,
            ],
            'results' => $results,
        ], $failed > 0 ? 207 : 200);
    }




    /**
     * Verify every stored object required by an asset before restoring it.
     */
    protected function restorableAssetError(
        string $library,
        int $userId,
        SiteMediaAsset|UserMediaAsset $asset,
    ): ?string {
        $settings = $this->getOrCreateSettings($library, $userId);
        $retentionDays = max(1, (int) ($settings->trash_retention_days ?? 30));
        $restoreDeadline = $asset->deleted_at?->copy()->addDays($retentionDays);

        if ($restoreDeadline !== null && now()->greaterThanOrEqualTo($restoreDeadline)) {

            return 'ASSET_RETENTION_EXPIRED';
        }

        if (! Storage::disk('media_private')->exists($asset->original_path)) {

            return 'ASSET_FILE_MISSING';
        }

        $sourceMime = (string) ($asset->metadata['source_mime_type'] ?? $asset->mime_type);

        if (! str_starts_with($sourceMime, 'image/')) {

            return null;
        }

        $table = $library === 'site' ? 'site_media_derivatives' : 'user_media_derivatives';
        $query = DB::table($table)

            ->where('asset_id', $asset->id)
            ->where('variant', 'webp')
            ->where('status', 'ready');

        if ($library === 'user') {
            $query->where('owner_user_id', $userId);
        }

        $derivative = $query->first();

        if ($derivative === null) {
            $canonicalOutput = ($asset->metadata['storage_strategy'] ?? null) === 'canonical_output';

            return $canonicalOutput || $sourceMime === 'image/webp'
                ? null
                : 'ASSET_DERIVATIVE_MISSING';
        }

        return Storage::disk('media_private')->exists((string) $derivative->storage_path)
            ? null
            : 'ASSET_DERIVATIVE_MISSING';
    }






    /** @return array<string, mixed> */
    protected function settingsPayload(\stdClass $settings): array
    {
        $allowedMimes = $settings->allowed_mimes === null
            ? $this->defaultAllowedMimes()
            : json_decode((string) $settings->allowed_mimes, true);

        if (! is_array($allowedMimes)) {
            $allowedMimes = $this->defaultAllowedMimes();
        }

        return [
            'max_file_bytes' => (int) $settings->max_file_bytes,
            'max_avatar_bytes' => (int) $settings->max_avatar_bytes,
            'max_image_width' => (int) $settings->max_image_width,
            'max_image_height' => (int) $settings->max_image_height,
            'webp_quality' => (int) $settings->webp_quality,
            'storage_quota_bytes' => (int) $settings->storage_quota_bytes,
            'max_image_bytes' => (int) $settings->max_image_bytes,
            'max_video_bytes' => (int) $settings->max_video_bytes,
            'max_audio_bytes' => (int) $settings->max_audio_bytes,
            'max_document_bytes' => (int) $settings->max_document_bytes,
            'max_font_bytes' => (int) $settings->max_font_bytes,
            'min_image_ppi' => (int) $settings->min_image_ppi,
            'max_image_ppi' => (int) $settings->max_image_ppi,
            'max_gif_frames' => (int) $settings->max_gif_frames,
            'trash_retention_days' => (int) ($settings->trash_retention_days ?? 30),
            'use_date_path' => (bool) $settings->use_date_path,
            'allowed_mimes' => $allowedMimes,
        ];
    }

    /** @return list<string> */
    protected function defaultAllowedMimes(): array
    {
        return array_keys(self::MIME_EXTENSIONS);
    }

    protected function verifyStoredFile(string $path, string $expectedChecksum, int $expectedBytes): bool
    {
        $disk = Storage::disk('media_private');

        if (! $disk->exists($path) || $disk->size($path) !== $expectedBytes) {

            return false;
        }

        $stream = $disk->readStream($path);

        if (! is_resource($stream)) {

            return false;
        }

        $hash = hash_init('sha256');

        try {

            while (! feof($stream)) {
                $chunk = fread($stream, 1048576);

                if (! is_string($chunk)) {

                    return false;
                }

                if ($chunk === '') {

                    break;
                }
                hash_update($hash, $chunk);
            }
        } finally {
            fclose($stream);
        }

        return hash_equals($expectedChecksum, hash_final($hash));
    }

    protected function mediaCategory(string $mime): string
    {
        return match (true) {
            str_starts_with($mime, 'image/') => 'images',
            str_starts_with($mime, 'video/') => 'videos',
            str_starts_with($mime, 'audio/') => 'audios',
            str_starts_with($mime, 'font/') || str_starts_with($mime, 'application/x-font-') => 'fonts',
            in_array($mime, ['application/pdf', 'text/plain', 'text/csv', 'application/msword'], true)
                || str_starts_with($mime, 'application/vnd.') => 'documents',
            default => 'other',
        };
    }

    /** @return array{0: float, 1: float} */
    protected function imagePpi(string $path, string $mime): array
    {
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data($path, 'IFD0', true, false);
            $ifd = is_array($exif) && is_array($exif['IFD0'] ?? null) ? $exif['IFD0'] : $exif;

            if (is_array($ifd)) {
                $unit = (int) ($ifd['ResolutionUnit'] ?? 0);
                $x = $this->parseRational($ifd['XResolution'] ?? null);
                $y = $this->parseRational($ifd['YResolution'] ?? null);

                if ($x !== null && $y !== null && in_array($unit, [2, 3], true)) {
                    $factor = $unit === 3 ? 2.54 : 1.0;

                    return [$x * $factor, $y * $factor];
                }
            }
        }

        if ($mime === 'image/jpeg') {

            return $this->jpegPpi($path);
        }

        if ($mime === 'image/png') {
            $stream = @fopen($path, 'rb');

            if (is_resource($stream)) {

                try {
                    fread($stream, 8);

                    while (! feof($stream)) {
                        $lengthBytes = fread($stream, 4);

                        if (! is_string($lengthBytes) || strlen($lengthBytes) !== 4) {

                            break;
                        }
                        $lengthData = unpack('Nlength', $lengthBytes);
                        $length = is_array($lengthData) ? (int) ($lengthData['length'] ?? 0) : 0;
                        $type = fread($stream, 4);

                        if (! is_string($type) || $length < 0) {

                            break;
                        }

                        if ($type === 'pHYs' && $length === 9) {
                            $physicalData = fread($stream, 9);
                            $physical = is_string($physicalData) ? unpack('Nx/Ny/Cunit', $physicalData) : false;

                            if (is_array($physical) && (int) ($physical['unit'] ?? 0) === 1) {

                                return [
                                    (float) ($physical['x'] ?? 0) * 0.0254,
                                    (float) ($physical['y'] ?? 0) * 0.0254,
                                ];
                            }

                            break;
                        }

                        if (fseek($stream, $length + 4, SEEK_CUR) !== 0) {

                            break;
                        }
                    }
                } finally {
                    fclose($stream);
                }
            }
        }

        return [72.0, 72.0];
    }

    /** @return array{0: float, 1: float} */
    protected function jpegPpi(string $path): array
    {
        $stream = @fopen($path, 'rb');

        if (! is_resource($stream)) {

            return [72.0, 72.0];
        }

        try {

            if (fread($stream, 2) !== "\xFF\xD8") {

                return [72.0, 72.0];
            }

            while (! feof($stream)) {
                $prefix = fread($stream, 1);

                if ($prefix !== "\xFF") {

                    break;
                }

                $markerByte = fread($stream, 1);

                while ($markerByte === "\xFF") {
                    $markerByte = fread($stream, 1);
                }

                if (! is_string($markerByte) || $markerByte === '' || $markerByte === "\x00") {

                    break;
                }

                $marker = ord($markerByte);

                if (in_array($marker, [0xD9, 0xDA], true)) {

                    break;
                }

                if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {

                    continue;
                }

                $lengthBytes = fread($stream, 2);

                if (! is_string($lengthBytes) || strlen($lengthBytes) !== 2) {

                    break;
                }
                $lengthData = unpack('nlength', $lengthBytes);
                $segmentLength = is_array($lengthData) ? (int) ($lengthData['length'] ?? 0) : 0;

                if ($segmentLength < 2) {

                    break;
                }

                if ($marker === 0xE0 && $segmentLength >= 16) {
                    $data = fread($stream, $segmentLength - 2);

                    if (is_string($data) && substr($data, 0, 5) === "JFIF\0") {
                        $unit = ord($data[7] ?? "\x00");
                        $xData = unpack('nvalue', substr($data, 8, 2));
                        $yData = unpack('nvalue', substr($data, 10, 2));
                        $x = is_array($xData) ? (float) ($xData['value'] ?? 0) : 0.0;
                        $y = is_array($yData) ? (float) ($yData['value'] ?? 0) : 0.0;

                        if ($x > 0 && $y > 0 && $unit === 1) {

                            return [$x, $y];
                        }

                        if ($x > 0 && $y > 0 && $unit === 2) {

                            return [$x * 2.54, $y * 2.54];
                        }

                        return [72.0, 72.0];
                    }
                } elseif (fseek($stream, $segmentLength - 2, SEEK_CUR) !== 0) {
                    break;
                }
            }
        } finally {
            fclose($stream);
        }

        return [72.0, 72.0];
    }

    protected function parseRational(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {

            return $value > 0 ? (float) $value : null;
        }

        if (! is_string($value) || ! is_numeric(str_replace('/', '', $value))) {

            return null;
        }

        $parts = explode('/', $value, 2);
        $numerator = (float) $parts[0];
        $denominator = isset($parts[1]) ? (float) $parts[1] : 1.0;

        return $denominator > 0 && $numerator > 0 ? $numerator / $denominator : null;
    }

    protected function identity(Request $request, CurrentAccount $accounts): int
    {
        $user = $request->user();
        abort_if($user === null, 401);
        $account = $accounts->forUser((int) $user->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return (int) $user->getAuthIdentifier();
    }

    protected function library(Request|string $request): string
    {
        $library = $request instanceof Request
            ? (string) $request->route('library', 'site')
            : $request;
        abort_unless(in_array($library, ['site', 'user'], true), 404);

        return $library;
    }

    /** @return EloquentBuilder<SiteMediaAsset>|EloquentBuilder<UserMediaAsset> */
    protected function assets(string $library, int $userId): EloquentBuilder
    {
        return $library === 'site'
            ? SiteMediaAsset::query()->where('processing_status', '<>', 'transfer_pending')
            : UserMediaAsset::query()->where('owner_user_id', $userId)->where('processing_status', '<>', 'transfer_pending');
    }

    protected function folder(string $library, int $userId, int $folderId): SiteMediaFolder|UserMediaFolder|null
    {
        return $library === 'site'
            ? SiteMediaFolder::query()->find($folderId)
            : UserMediaFolder::query()->where('owner_user_id', $userId)->find($folderId);
    }

    protected function isAnimatedGif(string $path): bool
    {
        if (! class_exists(\Imagick::class)) {

            throw new \RuntimeException('Imagick with animated WebP support is required for animated GIF conversion.');
        }

        $image = new \Imagick;

        try {
            $image->pingImage($path);

            return $image->getNumberImages() > 1;
        } finally {
            $image->clear();
            $image->destroy();
        }
    }

    /**
     * @return array{0: string, 1: int, 2: int}
     */
    protected function convertAnimatedGifToWebp(string $path, int $maxWidth, int $maxHeight, int $quality, int $maxFrames): array
    {
        if (! class_exists(\Imagick::class)) {

            throw new \RuntimeException('Imagick with animated WebP support is required for animated GIF conversion.');
        }

        $resourceLimits = [
            \Imagick::RESOURCETYPE_MEMORY => \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_MEMORY),
            \Imagick::RESOURCETYPE_MAP => \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_MAP),
            \Imagick::RESOURCETYPE_DISK => \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_DISK),
            \Imagick::RESOURCETYPE_FILE => \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_FILE),
            \Imagick::RESOURCETYPE_LISTLENGTH => \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_LISTLENGTH),
        ];

        foreach ([
            \Imagick::RESOURCETYPE_MEMORY => 256 * 1024 * 1024,
            \Imagick::RESOURCETYPE_MAP => 512 * 1024 * 1024,
            \Imagick::RESOURCETYPE_DISK => 1024 * 1024 * 1024,
            \Imagick::RESOURCETYPE_FILE => 2048,
            \Imagick::RESOURCETYPE_LISTLENGTH => max(1, $maxFrames + 1),
        ] as $resource => $limit) {
            \Imagick::setResourceLimit($resource, max($resourceLimits[$resource], $limit));
        }

        $probe = null;
        $source = null;
        $coalesced = null;
        $frames = null;
        $webpPath = null;
        $stage = 'inspect_source';

        try {
            $probe = new \Imagick;
            $probe->pingImage($path);
            $probe->setFirstIterator();
            $frameCount = $probe->getNumberImages();

            if ($frameCount > $maxFrames) {

                throw new \RuntimeException('Animated GIF exceeds the configured frame limit.');
            }

            $iterations = $probe->getImageIterations();
            $firstPage = $probe->getImagePage();
            $canvasWidth = (int) $firstPage['width'];
            $canvasHeight = (int) $firstPage['height'];
            $fullCanvasFrames = true;
            $decodedPixels = 0;
            $maxDecodedPixels = max(1, $maxWidth * $maxHeight);

            foreach ($probe as $frame) {
                $frameWidth = $frame->getImageWidth();
                $frameHeight = $frame->getImageHeight();
                $decodedPixels += $frameWidth * $frameHeight;
                $page = $frame->getImagePage();

                if (
                    $frameWidth !== $canvasWidth
                    || $frameHeight !== $canvasHeight
                    || (int) $page['x'] !== 0
                    || (int) $page['y'] !== 0
                ) {
                    $fullCanvasFrames = false;
                }
            }

            if (! $fullCanvasFrames) {
                $decodedPixels = $canvasWidth * $canvasHeight * $frameCount;
            }

            if ($decodedPixels > $maxDecodedPixels) {

                throw new \RuntimeException('Animated GIF exceeds the configured total decoded-pixel limit.');
            }

            $width = 0;
            $height = 0;

            if ($fullCanvasFrames) {
                $frames = new \Imagick;

                for ($frameIndex = 0; $frameIndex < $frameCount; $frameIndex++) {
                    $stage = 'read_frame_'.($frameIndex + 1);
                    $frame = new \Imagick;

                    try {
                        $frame->readImage($path.'['.$frameIndex.']');
                        $stage = 'thumbnail_frame_'.($frameIndex + 1);

                        if ($frame->getImageWidth() > $maxWidth || $frame->getImageHeight() > $maxHeight) {
                            $frame->thumbnailImage($maxWidth, $maxHeight, true, false);
                        }
                        $stage = 'format_frame_'.($frameIndex + 1);
                        $frame->setImageFormat('webp');
                        $stage = 'configure_frame_'.($frameIndex + 1);
                        $frame->setImageCompressionQuality($quality);
                        $frame->setImageDispose(\Imagick::DISPOSE_NONE);
                        $frame->setImagePage($frame->getImageWidth(), $frame->getImageHeight(), 0, 0);
                        $frame->setOption('webp:method', '6');

                        $width = max($width, $frame->getImageWidth());
                        $height = max($height, $frame->getImageHeight());
                        $stage = 'append_frame_'.($frameIndex + 1);
                        $frames->addImage($frame);
                    } finally {
                        $frame->clear();
                        $frame->destroy();
                    }
                }
            } else {
                $stage = 'coalesce_frames';
                $source = new \Imagick($path);
                $coalesced = $source->coalesceImages();
                $frames = $coalesced;

                if ($frames->getNumberImages() !== $frameCount) {

                    throw new \RuntimeException('Animated GIF frame count changed while preparing WebP output.');
                }

                for ($frameIndex = 0; $frameIndex < $frameCount; $frameIndex++) {
                    $stage = 'select_frame_'.($frameIndex + 1);

                    if (! $frames->setIteratorIndex($frameIndex)) {

                        throw new \RuntimeException('An animated GIF frame could not be selected.');
                    }

                    $stage = 'thumbnail_frame_'.($frameIndex + 1);

                    if ($frames->getImageWidth() > $maxWidth || $frames->getImageHeight() > $maxHeight) {
                        $frames->thumbnailImage($maxWidth, $maxHeight, true, false);
                    }
                    $stage = 'format_frame_'.($frameIndex + 1);
                    $frames->setImageFormat('webp');
                    $stage = 'configure_frame_'.($frameIndex + 1);
                    $frames->setImageCompressionQuality($quality);
                    $frames->setImageDispose(\Imagick::DISPOSE_NONE);
                    $frames->setImagePage($frames->getImageWidth(), $frames->getImageHeight(), 0, 0);
                    $frames->setOption('webp:method', '6');

                    $width = max($width, $frames->getImageWidth());
                    $height = max($height, $frames->getImageHeight());
                }
            }

            if ($frames->getNumberImages() !== $frameCount) {

                throw new \RuntimeException('Animated GIF frame count changed while preparing WebP output.');
            }

            $stage = 'write_webp';
            $frames->setFirstIterator();
            $frames->setImageIterations($iterations);

            $webpPath = tempnam(sys_get_temp_dir(), 'arshida-webp-');

            if (! is_string($webpPath)) {

                throw new \RuntimeException('A temporary WebP output file could not be created.');
            }

            $frames->writeImages('webp:'.$webpPath, true);
            $webp = file_get_contents($webpPath);

            if (! is_string($webp)) {

                throw new \RuntimeException('The animated WebP output could not be read.');
            }

            if (! $this->isAnimatedWebp($webp) || substr_count($webp, 'ANMF') !== $frameCount) {

                throw new \RuntimeException('ImageMagick did not preserve every animated GIF frame in WebP.');
            }

            return [$webp, $width, $height];
        } catch (Throwable $exception) {
            $activeResourceLimits = [];

            foreach (array_keys($resourceLimits) as $resource) {
                $activeResourceLimits[(string) $resource] = \Imagick::getResourceLimit($resource);
            }

            throw new \RuntimeException(
                'Animated GIF '.$stage.' failed: '.$exception->getMessage().' Resource limits: '.json_encode($activeResourceLimits),
                0,
                $exception,
            );
        } finally {

            if (is_string($webpPath) && is_file($webpPath)) {
                unlink($webpPath);
            }

            if ($frames instanceof \Imagick && $frames !== $coalesced) {
                $frames->clear();
                $frames->destroy();
            }

            if ($coalesced instanceof \Imagick) {
                $coalesced->clear();
                $coalesced->destroy();
            }

            if ($source instanceof \Imagick) {
                $source->clear();
                $source->destroy();
            }

            if ($probe instanceof \Imagick) {
                $probe->clear();
                $probe->destroy();
            }

            foreach ($resourceLimits as $resource => $limit) {
                \Imagick::setResourceLimit($resource, $limit);
            }
        }
    }

    protected function isAnimatedWebp(string $contents): bool
    {
        return substr_count($contents, 'ANMF') > 1 && str_contains($contents, 'ANIM');
    }

    protected function getOrCreateSettings(string $library, int $userId): \stdClass
    {
        $table = $this->settingsTable($library);
        $scope = $this->settingsScope($library, $userId);
        DB::table($table)->insertOrIgnore([
            ...$scope,
            'allowed_mimes' => json_encode($this->defaultAllowedMimes(), JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table($table)->where($scope)->first()
            ?? throw new \RuntimeException('Media library settings could not be initialized.');
    }

    protected function settingsTable(string $library): string
    {
        return $library === 'site' ? 'site_media_library_settings' : 'user_media_library_settings';
    }

    /** @return array{owner_user_id?: int} */
    protected function settingsScope(string $library, int $userId): array
    {
        return $library === 'site'
            ? ['id' => 1]
            : ['owner_user_id' => $userId];
    }

    /**
     * @param array{owner_user_id?: int|null, owner_name?: string|null, usage_count?: int, usage_status?: string} $ownership
     * @return array<string, mixed>
     */
    protected function assetPayload(SiteMediaAsset|UserMediaAsset $asset, string $library, array $ownership = []): array
    {
        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        if ($ownership === []) {
            $ownership = $this->assetOwnershipMetadata([$asset], $library)[(int) $asset->id] ?? [];
        }
        $ownerId = (int) ($ownership['owner_user_id'] ?? 0);
        $ownerName = $ownership['owner_name'] ?? null;
        $usageCount = (int) ($ownership['usage_count'] ?? 0);

        return [
            'id' => $asset->id,
            'name' => $asset->original_name,
            'mime_type' => $asset->mime_type,
            'is_animated' => $this->isAnimatedMediaAsset($asset),
            'extension' => $asset->extension,
            'size' => $asset->byte_size,
            'width' => $asset->width,
            'height' => $asset->height,
            'folder_id' => $library === 'site' ? $asset->folder_id : null,
            'alt' => $metadata['alt'] ?? '',
            'status' => $asset->processing_status,
            'created_at' => $asset->created_at,
            'download_path' => route('media.assets.download', ['library' => $library, 'assetId' => $asset->id]),
            'deleted_at' => $asset->deleted_at,
            'owner_user_id' => $ownerId > 0 ? $ownerId : null,
            'owner_name' => is_string($ownerName) && trim($ownerName) !== '' ? $ownerName : null,
            'usage_count' => $usageCount,
            'usage_status' => $ownership['usage_status'] ?? ($usageCount > 0 ? 'used' : 'unused'),
        ];
    }

    protected function isAnimatedMediaAsset(SiteMediaAsset|UserMediaAsset $asset): bool
    {
        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        if (($metadata['is_animated'] ?? false) === true) {
            return true;
        }

        $sourceMime = (string) ($metadata['source_mime_type'] ?? $asset->mime_type);

        return $sourceMime === 'image/gif' && ! array_key_exists('is_animated', $metadata);
    }

    /**
     * @param array<int, SiteMediaAsset|UserMediaAsset> $assets
     * @return array<int, array{owner_user_id: int|null, owner_name: string|null, usage_count: int, usage_status: string}>
     */
    protected function assetOwnershipMetadata(array $assets, string $library): array
    {
        if ($assets === []) {

            return [];
        }

        $firstAsset = reset($assets);
        $assetIds = array_values(array_map(static fn (SiteMediaAsset|UserMediaAsset $asset): int => (int) $asset->id, $assets));
        $ownerIds = [];
        $usageCounts = [];
        $lineageOwners = [];

        if ($library === 'site') {
            $lineages = DB::table('media_asset_transfer_lineages')

                ->where('destination_library', 'site')
                ->whereIn('destination_asset_id', $assetIds)
                ->get(['destination_asset_id', 'original_owner_user_id']);

            foreach ($lineages as $lineage) {
                $lineageOwners[(int) $lineage->destination_asset_id] = (int) ($lineage->original_owner_user_id ?? 0);
            }

            foreach ($assets as $asset) {
                $assetId = (int) $asset->id;
                $ownerIds[$assetId] = array_key_exists($assetId, $lineageOwners)
                    ? $lineageOwners[$assetId]
                    : (int) ($asset->getAttribute('uploaded_by_user_id') ?? 0);
            }

            $usageCounts = DB::table('site_media_usages')

                ->whereIn('asset_id', $assetIds)
                ->select('asset_id')
                ->selectRaw('COUNT(*) as usage_count')
                ->groupBy('asset_id')
                ->pluck('usage_count', 'asset_id')
                ->all();

            if (DB::getSchemaBuilder()->hasTable('site_media_watermark_presets')) {
                $watermarkCounts = DB::table('site_media_watermark_presets')

                    ->whereIn('logo_asset_id', $assetIds)
                    ->select('logo_asset_id')
                    ->selectRaw('COUNT(*) as usage_count')
                    ->groupBy('logo_asset_id')
                    ->pluck('usage_count', 'logo_asset_id')
                    ->all();

                foreach ($watermarkCounts as $assetId => $count) {
                    $usageCounts[$assetId] = (int) ($usageCounts[$assetId] ?? 0) + (int) $count;
                }
            }
        } else {
            foreach ($assets as $asset) {
                $ownerIds[(int) $asset->id] = (int) $asset->getAttribute('owner_user_id');
            }

            $usageCounts = DB::table('users')
                ->whereIn('avatar_asset_id', $assetIds)
                ->select('avatar_asset_id')
                ->selectRaw('COUNT(*) as usage_count')
                ->groupBy('avatar_asset_id')
                ->pluck('usage_count', 'avatar_asset_id')
                ->all();

            if (DB::getSchemaBuilder()->hasTable('user_media_watermark_presets')) {
                $watermarkCounts = DB::table('user_media_watermark_presets')

                    ->whereIn('logo_asset_id', $assetIds)
                    ->select('logo_asset_id')
                    ->selectRaw('COUNT(*) as usage_count')
                    ->groupBy('logo_asset_id')
                    ->pluck('usage_count', 'logo_asset_id')
                    ->all();

                foreach ($watermarkCounts as $assetId => $count) {
                    $usageCounts[$assetId] = (int) ($usageCounts[$assetId] ?? 0) + (int) $count;
                }
            }
        }

        $uniqueOwnerIds = array_values(array_unique(array_filter($ownerIds, static fn (int $ownerId): bool => $ownerId > 0)));
        $names = $uniqueOwnerIds === []
            ? []
            : DB::table('users')->whereIn('id', $uniqueOwnerIds)->pluck('name', 'id')->all();

        $result = [];
        foreach ($assets as $asset) {
            $assetId = (int) $asset->id;
            $ownerId = (int) ($ownerIds[$assetId] ?? 0);
            $usageCount = (int) ($usageCounts[$assetId] ?? 0);
            $ownerName = $ownerId > 0 ? ($names[$ownerId] ?? null) : null;
            $result[$assetId] = [
                'owner_user_id' => $ownerId > 0 ? $ownerId : null,
                'owner_name' => is_string($ownerName) && trim($ownerName) !== '' ? $ownerName : null,
                'usage_count' => $usageCount,
                'usage_status' => $usageCount > 0 ? 'used' : 'unused',
            ];
        }

        return $result;
    }

    /** @param array<string, mixed> $metadata */
    protected function recordAudit(
        string $library,
        int $userId,
        ?int $assetId,
        ?int $folderId,
        string $action,
        Request $request,
        array $metadata = [],
        ?int $ownerId = null,
    ): void {
        $event = [
            'actor_user_id' => $userId,
            'asset_id' => $assetId,
            'action' => $action,
            'request_id' => $request->attributes->get('request_id'),
            'metadata' => json_encode((object) $metadata, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ];

        if ($library === 'site') {
            $event['folder_id'] = $folderId;
            DB::table('site_media_audit_events')->insert($event);

            return;
        }

        $event['owner_user_id'] = $ownerId ?? $userId;
        DB::table('user_media_audit_events')->insert($event);
    }

    protected function scanForMalware(
        string $sourcePath,
        string $contents,
        string $library,
        int $actorUserId,
        Request $request,
    ): ?JsonResponse {
        try {
            $requestId = $request->attributes->get('request_id');
            $result = app(MalwareScanService::class)->scan(
                $sourcePath,
                $library,
                $actorUserId,
                is_string($requestId) ? $requestId : null,
            );
        } catch (Throwable $exception) {
            Log::warning('Media malware scan could not be completed.', [
                'request_id' => $request->attributes->get('request_id'),
                'library' => $library,
                'exception' => $exception::class,
            ]);

            return $this->failure('MALWARE_SCAN_UNAVAILABLE', 'بررسی امنیتی فایل انجام نشد؛ فایل پذیرفته نشد. لطفاً بعداً دوباره تلاش کنید.', 503);
        }

        if ($result->status === 'infected') {
            return $this->failure('FILE_REJECTED_MALWARE', 'فایل بارگذاری‌شده به‌عنوان بدافزار شناسایی شد و پذیرفته نشد.', 422);
        }

        if (! $result->isClean()) {
            return $this->failure('MALWARE_SCAN_UNAVAILABLE', 'بررسی امنیتی فایل انجام نشد؛ فایل پذیرفته نشد. لطفاً بعداً دوباره تلاش کنید.', 503);
        }

        if (! is_string($result->sha256) || ! hash_equals($result->sha256, hash('sha256', $contents))) {
            return $this->failure('MALWARE_SCAN_INTEGRITY_FAILED', 'محتوای فایل هنگام بررسی امنیتی تغییر کرده است؛ فایل پذیرفته نشد.', 503);
        }

        return null;
    }

    /** @param array<string, mixed> $details */
    protected function failure(string $code, string $message, int $status, array $details = []): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => $code,
                'message' => $message,
                'request_id' => request()->attributes->get('request_id'),
                ...$details,
            ],
        ], $status);
    }
}
