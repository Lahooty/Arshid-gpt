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

final class MediaVersionController extends AbstractMediaLibraryController
{

    public function versionHistory(Request $request, string $library, int|string $assetId, CurrentAccount $accounts): JsonResponse
    {
        $assetId = (int) $assetId;
        $userId = $this->identity($request, $accounts);
        $library = $this->library($library);
        $asset = $this->assets($library, $userId)->find($assetId);

        if ($asset === null) {

            return $this->failure('ASSET_NOT_FOUND', 'فایل موردنظر پیدا نشد یا در دسترس نیست.', 404);
        }

        $table = $library === 'site' ? 'site_media_asset_versions' : 'user_media_asset_versions';
        $query = DB::table($table)

            ->where('asset_id', $assetId);

        if ($library === 'user') {
            $query->where('owner_user_id', $userId);
        }

        // Apply the complete ownership scope before reading any version metadata.
        $currentVersion = ((int) ((clone $query)->max('version_number') ?? 0)) + 1;
        $versions = (clone $query)
            ->whereNull('deleted_at')
            ->orderByDesc('version_number')
            ->get();

        return response()->json([
            'asset_id' => $assetId,
            'current_version' => [
                'version_number' => $currentVersion,
                'checksum_sha256' => $asset->checksum_sha256,
                'byte_size' => $asset->byte_size,
                'created_at' => $asset->updated_at,
                'is_current' => true,
            ],
            'versions' => $versions->map(static fn (object $version): array => [
                'id' => (int) $version->id,
                'version_number' => (int) $version->version_number,
                'checksum_sha256' => (string) $version->checksum_sha256,
                'byte_size' => (int) $version->byte_size,
                'created_at' => $version->created_at,
                'created_by_user_id' => $version->created_by_user_id ?? null,
                'is_current' => false,
            ])->values(),
        ]);
    }


    public function replaceVersion(Request $request, string $library, int|string $assetId, CurrentAccount $accounts): JsonResponse
    {
        $assetId = (int) $assetId;
        $userId = $this->identity($request, $accounts);
        $library = $this->library($library);
        $validated = $request->validate([
            'file' => ['required', 'file'],
            'editor_output' => ['sometimes', 'boolean'],
            'editor_crop_applied' => ['required_if:editor_output,1', 'boolean'],
            'editor_crop_ratio' => ['required_if:editor_output,1', 'in:'.implode(',', MediaCropRatioPolicy::SUPPORTED)],
            'editor_crop_width' => ['required_if:editor_output,1', 'integer', 'min:1'],
            'editor_crop_height' => ['required_if:editor_output,1', 'integer', 'min:1'],
        ]);
        $editorOutput = filter_var($validated['editor_output'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $editorCropApplied = filter_var($validated['editor_crop_applied'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $file = $request->file('file');

        if ($file === null || ! $file->isValid()) {

            return $this->failure('UPLOAD_INVALID', 'فایل بارگذاری‌شده معتبر نیست.', 422);
        }

        $asset = $this->assets($library, $userId)->lockForUpdate()->find($assetId);

        if ($asset === null || $asset->processing_status !== 'ready') {

            return $this->failure('ASSET_NOT_FOUND', 'فایل موردنظر پیدا نشد یا در دسترس نیست.', 404);
        }

        $sourcePath = $file->getRealPath();

        if (! is_string($sourcePath) || ! is_file($sourcePath)) {

            return $this->failure('UPLOAD_INVALID', 'فایل بارگذاری‌شده معتبر نیست.', 422);
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $sourceMime = $finfo->file($sourcePath);
        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        $expectedSourceMime = (string) ($metadata['source_mime_type'] ?? $asset->mime_type);

        $editorPngOutput = $editorOutput
            && $sourceMime === 'image/png'
            && in_array($expectedSourceMime, self::IMAGE_MIMES, true);

        if (! is_string($sourceMime) || $sourceMime === ''
            || ($sourceMime !== $expectedSourceMime && ! $editorPngOutput)) {

            return $this->failure('FILE_TYPE_NOT_ALLOWED', 'فرمت فایل جایگزین باید با فرمت منبع فایل فعلی یکسان باشد؛ خروجی PNG ویرایشگر تصویر نیز پذیرفته می‌شود.', 415);
        }

        $isImage = in_array($sourceMime, self::IMAGE_MIMES, true);

        if ($editorOutput && ! $isImage) {
            return $this->failure('EDITOR_OUTPUT_INVALID', 'خروجی ویرایشگر فقط برای تصویر پذیرفته می‌شود.', 422);
        }
        if ($editorOutput && $this->isAnimatedMediaAsset($asset)) {
            return $this->failure('ANIMATED_IMAGE_EDITOR_UNSUPPORTED', 'ویرایشگر فعلی فریم‌های تصویر متحرک را حفظ نمی‌کند؛ ذخیره این خروجی برای جلوگیری از حذف انیمیشن متوقف شد.', 422);
        }

        if ($library === 'site' && $isImage) {
            $usageCount = SiteMediaUsage::query()

                ->where('asset_id', $assetId)
                ->count();

            if ($usageCount > 1) {

                return $this->failure(
                    'ASSET_IMAGE_EDIT_BLOCKED_MULTIPLE_USAGES',
                    'این تصویر در بیش از یک محل فعال استفاده شده است؛ برای جلوگیری از تغییر ناخواسته سایر بخش‌ها، امکان برش یا تغییر ابعاد آن وجود ندارد. از ذخیره و کپی استفاده کنید.',
                    409,
                    ['usage_count' => $usageCount, 'recommended_action' => 'save_and_copy'],
                );
            }
        }

        $settings = $this->getOrCreateSettings($library, $userId);
        $allowedMimes = $settings->allowed_mimes === null
            ? $this->defaultAllowedMimes()
            : json_decode((string) $settings->allowed_mimes, true);

        if (! is_array($allowedMimes)) {
            $allowedMimes = $this->defaultAllowedMimes();
        }

        if (! in_array($sourceMime, $allowedMimes, true)) {

            return $this->failure('FILE_TYPE_NOT_ALLOWED', 'فرمت این فایل در تنظیمات کتابخانه مجاز نیست.', 415);
        }

        $categoryLimit = match ($this->mediaCategory($sourceMime)) {
            'images' => (int) $settings->max_image_bytes,
            'videos' => (int) $settings->max_video_bytes,
            'audios' => (int) $settings->max_audio_bytes,
            'documents' => (int) $settings->max_document_bytes,
            'fonts' => (int) $settings->max_font_bytes,
            default => (int) $settings->max_file_bytes,
        };
        $isAvatar = ($metadata['is_avatar'] ?? false) === true;
        $libraryFileLimit = $isAvatar
            ? (int) $settings->max_avatar_bytes
            : (int) $settings->max_file_bytes;
        $maxBytes = min($libraryFileLimit, $categoryLimit);

        if ($file->getSize() > $maxBytes) {

            return $this->failure('FILE_TOO_LARGE', 'حجم فایل از حداکثر مجاز بیشتر است.', 413);
        }

        $contents = file_get_contents($sourcePath);

        if (! is_string($contents) || $contents === '') {

            return $this->failure('FILE_PROCESSING_FAILED', 'خواندن فایل جایگزین انجام نشد.', 422);
        }

        $scanFailure = $this->scanForMalware($sourcePath, $contents, $library, $userId, $request);
        if ($scanFailure !== null) {
            return $scanFailure;
        }

        $sourceChecksum = hash('sha256', $contents);

        if (hash_equals((string) ($asset->source_checksum_sha256 ?? ''), $sourceChecksum)) {

            return response()->json(['message' => 'محتوای فایل تغییری نکرده است.', 'duplicate' => true, 'asset' => $this->assetPayload($asset, $library)]);
        }

        $width = null;
        $height = null;
        $imagePpi = null;
        $processedContents = null;
        $outputMime = $sourceMime;
        $outputExtension = (string) $asset->extension;

        try {

            if ($isImage) {
                $dimensions = @getimagesize($sourcePath);

                if ($dimensions === false) {

                    return $this->failure('FILE_CORRUPTED', 'فایل تصویر قابل پردازش نیست.', 422);
                }

                $width = (int) $dimensions[0];
                $height = (int) $dimensions[1];

                if ($editorOutput && $editorCropApplied) {
                    $processingPolicy = app(MediaProcessingPolicyResolver::class)->forLibrary($library);
                    $cropPolicy = $processingPolicy['media_types']['images']['crop'] ?? [];
                    if (! MediaCropRatioPolicy::allowsEditorSelection(
                        $cropPolicy,
                        (string) $validated['editor_crop_ratio'],
                        (int) $validated['editor_crop_width'],
                        (int) $validated['editor_crop_height'],
                    )) {
                        return $this->failure('MEDIA_CROP_POLICY_VIOLATION', 'محدوده برش با سیاست این کتابخانه مطابقت ندارد.', 422);
                    }
                }

                if (
                    $width < 1
                    || $height < 1
                    || $width > (int) $settings->max_image_width
                    || $height > (int) $settings->max_image_height
                ) {

                    return $this->failure('IMAGE_DIMENSIONS_EXCEEDED', 'ابعاد تصویر از حداکثر مجاز بیشتر است.', 422);
                }

                [$ppiX, $ppiY] = $this->imagePpi($sourcePath, $sourceMime);
                $imagePpi = ['x' => $ppiX, 'y' => $ppiY];
                $minPpi = (int) $settings->min_image_ppi;
                $maxPpi = (int) $settings->max_image_ppi;

                if ($ppiX < $minPpi || $ppiY < $minPpi || $ppiX > $maxPpi || $ppiY > $maxPpi) {

                    return $this->failure('IMAGE_PPI_INVALID', 'وضوح چاپ تصویر باید در محدوده مجاز تنظیمات باشد.', 422);
                }

                if ($sourceMime === 'image/gif' && $this->isAnimatedGif($sourcePath)) {
                    [$processedContents, $width, $height] = $this->convertAnimatedGifToWebp(
                        $sourcePath,
                        (int) $settings->max_image_width,
                        (int) $settings->max_image_height,
                        (int) $settings->webp_quality,
                        (int) $settings->max_gif_frames,
                    );
                } else {
                    $manager = new ImageManager(new Driver);
                    $image = $manager->read($sourcePath)->scaleDown(
                        width: (int) $settings->max_image_width,
                        height: (int) $settings->max_image_height,
                    );
                    $processedContents = $image->toWebp((int) $settings->webp_quality)->toString();
                    $width = $image->width();
                    $height = $image->height();
                }

                $outputMime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($processedContents);

                if (
                    $outputMime !== 'image/webp'
                    || substr($processedContents, 0, 4) !== 'RIFF'
                    || substr($processedContents, 8, 4) !== 'WEBP'
                ) {

                    return $this->failure('IMAGE_PROCESSING_FAILED', 'تبدیل تصویر به WebP کامل نشد؛ فایل فعلی بدون تغییر باقی ماند.', 422);
                }

                if ($sourceMime === 'image/gif' && $this->isAnimatedGif($sourcePath) && ! $this->isAnimatedWebp($processedContents)) {

                    return $this->failure('IMAGE_ANIMATION_LOST', 'حفظ فریم‌های تصویر متحرک انجام نشد؛ فایل فعلی بدون تغییر باقی ماند.', 422);
                }

                $outputExtension = 'webp';
            }
        } catch (Throwable $exception) {
            Log::warning('Media asset replacement processing failed.', [
                'request_id' => $request->attributes->get('request_id'),
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            return $this->failure('FILE_PROCESSING_FAILED', 'پردازش فایل جایگزین انجام نشد؛ فایل فعلی بدون تغییر باقی ماند.', 422);
        }

        $finalContents = $processedContents ?? $contents;

        if (strlen($finalContents) > $maxBytes) {

            return $this->failure('FILE_TOO_LARGE', 'حجم فایل پردازش‌شده از سقف تنظیم‌شده بیشتر است.', 413);
        }
        $checksum = hash('sha256', $finalContents);

        $diskName = (string) $asset->storage_disk;
        $disk = Storage::disk($diskName);
        $createdPaths = [];
        $removedDerivatives = [];

        try {
            $result = DB::transaction(function () use (
                $library, $userId, $assetId, $asset, $disk, $diskName, $finalContents, $checksum,
                $sourceChecksum, $contents, $sourceMime, $outputMime, $outputExtension, $width, $height, $isImage,
                $imagePpi, $processedContents, $settings, &$createdPaths, &$removedDerivatives, $request,
            ): array {
                $locked = $this->assets($library, $userId)->lockForUpdate()->find($assetId);

                if ($locked === null || $locked->original_path !== $asset->original_path) {

                    throw new \RuntimeException('Asset changed during replacement.');
                }

                if ($library === 'site' && $isImage) {
                    $usageCount = SiteMediaUsage::query()

                        ->where('asset_id', $assetId)
                        ->count();

                    if ($usageCount > 1) {

                        return ['blocked_multiple_usages' => $usageCount, 'settings_changed' => false, 'quota_exceeded' => false];
                    }
                }

                $lockedSettings = DB::table($this->settingsTable($library))
                    ->where($this->settingsScope($library, $userId))
                    ->lockForUpdate()
                    ->first();

                if ($lockedSettings === null) {

                    throw new \RuntimeException('Media library settings could not be locked.');
                }

                if ($this->settingsPayload($settings) !== $this->settingsPayload($lockedSettings)) {

                    return ['settings_changed' => true, 'quota_exceeded' => false];
                }

                $usedBytes = $library === 'site'
                    ? (int) DB::table('site_media_assets')->sum('byte_size')
                    : (int) DB::table('user_media_assets')

                        ->where('owner_user_id', $userId)
                        ->sum('byte_size');
                $usedBytes = max(0, $usedBytes - (int) $locked->byte_size);

                if ($usedBytes + strlen($finalContents) > (int) $lockedSettings->storage_quota_bytes) {

                    return ['settings_changed' => false, 'quota_exceeded' => true];
                }

                $currentPath = (string) $locked->original_path;

                if (! $disk->exists($currentPath)) {

                    throw new \RuntimeException('Current asset file is missing.');
                }
                $currentContents = $disk->get($currentPath);
                $currentChecksum = hash('sha256', $currentContents);

                if (! hash_equals((string) $locked->checksum_sha256, $currentChecksum)) {

                    throw new \RuntimeException('Current asset checksum verification failed.');
                }

                $table = $library === 'site' ? 'site_media_asset_versions' : 'user_media_asset_versions';
                $versionQuery = DB::table($table)->where('asset_id', $assetId);

                if ($library === 'user') {
                    $versionQuery->where('owner_user_id', $userId);
                }
                $versionNumber = ((int) ($versionQuery->max('version_number') ?? 0)) + 1;
                $base = dirname($currentPath).'/versions/'.$assetId;
                $versionPath = $base.'/v'.$versionNumber.'-'.Str::random(20).'.'.(string) $locked->extension;
                $newPath = dirname($currentPath).'/current/'.Str::random(40).'.'.$outputExtension;

                // Track before copy because an interrupted copy can leave a partial snapshot.
                $createdPaths[] = $versionPath;

                if (! $disk->copy($currentPath, $versionPath)) {

                    throw new \RuntimeException('Current asset snapshot could not be stored.');
                }

                if (! hash_equals($currentChecksum, hash('sha256', $disk->get($versionPath)))) {

                    throw new \RuntimeException('Current asset snapshot verification failed.');
                }
                // Track before write because a failed write can still create a partial destination.
                $createdPaths[] = $newPath;

                if (! $disk->put($newPath, $finalContents)) {

                    throw new \RuntimeException('Replacement file could not be stored.');
                }

                if (! hash_equals($checksum, hash('sha256', $disk->get($newPath)))) {

                    throw new \RuntimeException('Replacement file verification failed.');
                }

                if ($outputMime !== (new \finfo(FILEINFO_MIME_TYPE))->file($disk->path($newPath))) {

                    throw new \RuntimeException('Replacement MIME verification failed.');
                }

                $versionAttributes = [
                    'asset_id' => $assetId,
                    'version_number' => $versionNumber,
                    'storage_disk' => $diskName,
                    'original_path' => $versionPath,
                    'checksum_sha256' => $currentChecksum,
                    'byte_size' => strlen($currentContents),
                    'created_at' => now(),
                ];

                if ($library === 'site') {
                    $versionAttributes['created_by_user_id'] = $userId;
                } else {
                    $versionAttributes['owner_user_id'] = $userId;
                }
                DB::table($table)->insert($versionAttributes);

                $derivativeTable = $library === 'site' ? 'site_media_derivatives' : 'user_media_derivatives';
                $derivativeQuery = DB::table($derivativeTable)->where('asset_id', $assetId);

                if ($library === 'user') {
                    $derivativeQuery->where('owner_user_id', $userId);
                }
                $removedDerivatives = $derivativeQuery->get(['storage_disk', 'storage_path'])->all();
                $derivativeQuery->delete();

                $metadata = is_array($locked->metadata) ? $locked->metadata : [];
                $metadata['source_mime_type'] = $sourceMime;
                $metadata['source_checksum_sha256'] = $sourceChecksum;
                $metadata['source_byte_size'] = strlen($contents);
                $metadata['storage_strategy'] = 'canonical_output';
                $metadata['image_ppi'] = $imagePpi;
                $metadata['webp_quality'] = $processedContents !== null ? (int) $settings->webp_quality : null;
                $locked->original_path = $newPath;
                $locked->storage_disk = $diskName;
                $locked->mime_type = $outputMime;
                $locked->extension = $outputExtension;
                $locked->byte_size = strlen($finalContents);
                $locked->checksum_sha256 = $checksum;
                $locked->source_checksum_sha256 = $sourceChecksum;
                $locked->source_byte_size = strlen($contents);
                $locked->width = $width;
                $locked->height = $height;
                $locked->metadata = $metadata;
                $locked->save();

                $this->recordAudit($library, $userId, $assetId, $locked->folder_id, 'asset.version_created', $request, [
                    'version_number' => $versionNumber,
                    'source_mime_type' => $sourceMime,
                    'mime_type' => $outputMime,
                    'source_checksum_sha256' => $sourceChecksum,
                    'checksum_sha256' => $checksum,
                ]);

                return ['asset' => $locked->fresh() ?? $locked, 'version_number' => $versionNumber + 1, 'settings_changed' => false, 'quota_exceeded' => false];
            });
        } catch (Throwable $exception) {

            foreach (array_unique($createdPaths) as $path) {
                $disk->delete($path);
            }
            Log::warning('Media asset replacement failed.', [
                'request_id' => $request->attributes->get('request_id'),
                'exception' => $exception::class,
            ]);

            return $this->failure('VERSION_REPLACE_FAILED', 'جایگزینی فایل انجام نشد و نسخه قبلی حفظ شد.', 409);
        }

        if ($result['settings_changed']) {

            return $this->failure('MEDIA_SETTINGS_CHANGED', 'تنظیمات کتابخانه هنگام پردازش تغییر کرد؛ نسخه فعلی دست‌نخورده ماند. درخواست را دوباره ارسال کنید.', 409);
        }

        if ($result['quota_exceeded']) {

            return $this->failure('STORAGE_QUOTA_EXCEEDED', 'سهمیه فضای ذخیره‌سازی کتابخانه کافی نیست.', 413);
        }

        if (isset($result['blocked_multiple_usages'])) {

            return $this->failure(
                'ASSET_IMAGE_EDIT_BLOCKED_MULTIPLE_USAGES',
                'این تصویر در بیش از یک محل فعال استفاده شده است؛ برای جلوگیری از تغییر ناخواسته سایر بخش‌ها، امکان برش یا تغییر ابعاد آن وجود ندارد. از ذخیره و کپی استفاده کنید.',
                409,
                ['usage_count' => (int) $result['blocked_multiple_usages'], 'recommended_action' => 'save_and_copy'],
            );
        }

        foreach ($removedDerivatives as $derivative) {

            try {
                Storage::disk((string) $derivative->storage_disk)->delete((string) $derivative->storage_path);
            } catch (Throwable $exception) {
                Log::warning('Stale media derivative cleanup failed.', ['asset_id' => $assetId, 'exception' => $exception::class]);
            }
        }

        return response()->json([
            'message' => 'فایل جایگزین شد و نسخه قبلی در تاریخچه نگهداری شد.',
            'current_version' => $result['version_number'],
            'asset' => $this->assetPayload($result['asset'], $library),
        ]);
    }


    public function restoreVersion(Request $request, string $library, int|string $assetId, int|string $versionId, CurrentAccount $accounts): JsonResponse
    {
        $assetId = (int) $assetId;
        $versionId = (int) $versionId;
        $userId = $this->identity($request, $accounts);
        $library = $this->library($library);
        $asset = $this->assets($library, $userId)->lockForUpdate()->find($assetId);

        if ($asset === null || $asset->processing_status !== 'ready') {

            return $this->failure('ASSET_NOT_FOUND', 'فایل موردنظر پیدا نشد یا در دسترس نیست.', 404);
        }

        $table = $library === 'site' ? 'site_media_asset_versions' : 'user_media_asset_versions';
        $versionQuery = DB::table($table)->where('asset_id', $assetId)->where('id', $versionId);
        $versionQuery->whereNull('deleted_at');

        if ($library === 'user') {
            $versionQuery->where('owner_user_id', $userId);
        }
        $version = $versionQuery->first();

        if ($version === null) {

            return $this->failure('VERSION_NOT_FOUND', 'نسخه موردنظر پیدا نشد.', 404);
        }

        $sourceDisk = Storage::disk((string) $version->storage_disk);

        if (! $sourceDisk->exists((string) $version->original_path)) {

            return $this->failure('VERSION_RESTORE_FAILED', 'فایل این نسخه در دسترس نیست؛ نسخه فعلی تغییری نکرد.', 409);
        }
        $versionContents = $sourceDisk->get((string) $version->original_path);

        if (! hash_equals((string) $version->checksum_sha256, hash('sha256', $versionContents))) {

            return $this->failure('VERSION_RESTORE_FAILED', 'سلامت فایل نسخه تأیید نشد؛ نسخه فعلی تغییری نکرد.', 409);
        }

        $diskName = (string) $asset->storage_disk;
        $disk = Storage::disk($diskName);
        $createdPaths = [];
        $removedDerivatives = [];

        try {
            $result = DB::transaction(function () use (
                $library, $userId, $assetId, $versionId, $asset, $version, $versionContents, $disk, $diskName,
                $table, &$createdPaths, &$removedDerivatives, $request,
            ): array {
                $locked = $this->assets($library, $userId)->lockForUpdate()->find($assetId);

                if ($locked === null || $locked->original_path !== $asset->original_path) {

                    throw new \RuntimeException('Asset changed during version restore.');
                }
                $currentPath = (string) $locked->original_path;

                if (! $disk->exists($currentPath)) {

                    throw new \RuntimeException('Current asset file is missing.');
                }
                $currentContents = $disk->get($currentPath);
                $currentChecksum = hash('sha256', $currentContents);
                $versionQuery = DB::table($table)->where('asset_id', $assetId)->where('id', $version->id);
                $versionQuery->whereNull('deleted_at');

                if ($library === 'user') {
                    $versionQuery->where('owner_user_id', $userId);
                }

                if (! $versionQuery->exists()) {

                    throw new \RuntimeException('Selected version is no longer available.');
                }
                $maxQuery = DB::table($table)->where('asset_id', $assetId);

                if ($library === 'user') {
                    $maxQuery->where('owner_user_id', $userId);
                }
                $versionNumber = ((int) ($maxQuery->max('version_number') ?? 0)) + 1;
                $snapshotPath = dirname($currentPath).'/versions/'.$assetId.'/v'.$versionNumber.'-'.Str::random(20).'.'.(string) $locked->extension;
                $newPath = dirname($currentPath).'/current/'.Str::random(40).'.'.(string) $locked->extension;

                if (! $disk->copy($currentPath, $snapshotPath)) {

                    throw new \RuntimeException('Current asset snapshot could not be stored.');
                }
                $createdPaths[] = $snapshotPath;

                if (! hash_equals($currentChecksum, hash('sha256', $disk->get($snapshotPath)))) {

                    throw new \RuntimeException('Current asset snapshot verification failed.');
                }

                if (! $disk->put($newPath, $versionContents)) {

                    throw new \RuntimeException('Selected version could not be restored.');
                }
                $createdPaths[] = $newPath;

                if (! hash_equals((string) $version->checksum_sha256, hash('sha256', $disk->get($newPath)))) {

                    throw new \RuntimeException('Restored file verification failed.');
                }

                $versionAttributes = [
                    'asset_id' => $assetId,
                    'version_number' => $versionNumber,
                    'storage_disk' => $diskName,
                    'original_path' => $snapshotPath,
                    'checksum_sha256' => $currentChecksum,
                    'byte_size' => strlen($currentContents),
                    'created_at' => now(),
                ];

                if ($library === 'site') {
                    $versionAttributes['created_by_user_id'] = $userId;
                } else {
                    $versionAttributes['owner_user_id'] = $userId;
                }
                DB::table($table)->insert($versionAttributes);

                $derivativeTable = $library === 'site' ? 'site_media_derivatives' : 'user_media_derivatives';
                $derivativeQuery = DB::table($derivativeTable)->where('asset_id', $assetId);

                if ($library === 'user') {
                    $derivativeQuery->where('owner_user_id', $userId);
                }
                $removedDerivatives = $derivativeQuery->get(['storage_disk', 'storage_path'])->all();
                $derivativeQuery->delete();

                $metadata = $locked->metadata ?? [];
                $metadata['source_mime_type'] = (string) $locked->mime_type;
                $metadata['source_checksum_sha256'] = (string) $version->checksum_sha256;
                $metadata['source_byte_size'] = (int) $version->byte_size;
                $metadata['storage_strategy'] = 'canonical_output';
                $locked->original_path = $newPath;
                $locked->storage_disk = $diskName;
                $locked->byte_size = (int) $version->byte_size;
                $locked->checksum_sha256 = (string) $version->checksum_sha256;
                $locked->source_checksum_sha256 = (string) $version->checksum_sha256;
                $locked->source_byte_size = (int) $version->byte_size;
                $locked->metadata = $metadata;
                $locked->save();

                $this->recordAudit($library, $userId, $assetId, $locked->folder_id, 'asset.version_restored', $request, [
                    'restored_version_id' => $versionId,
                    'restored_version_number' => (int) $version->version_number,
                    'new_current_version' => $versionNumber + 1,
                ]);

                return ['asset' => $locked->fresh() ?? $locked, 'current_version' => $versionNumber + 1];
            });
        } catch (Throwable $exception) {

            foreach (array_unique($createdPaths) as $path) {
                $disk->delete($path);
            }
            Log::warning('Media asset version restore failed.', [
                'request_id' => $request->attributes->get('request_id'),
                'exception' => $exception::class,
            ]);

            return $this->failure('VERSION_RESTORE_FAILED', 'بازیابی نسخه انجام نشد و نسخه فعلی حفظ شد.', 409);
        }

        foreach ($removedDerivatives as $derivative) {

            try {
                Storage::disk((string) $derivative->storage_disk)->delete((string) $derivative->storage_path);
            } catch (Throwable $exception) {
                Log::warning('Stale media derivative cleanup failed.', ['asset_id' => $assetId, 'exception' => $exception::class]);
            }
        }

        return response()->json([
            'message' => 'نسخه انتخاب‌شده بازیابی شد؛ نسخه قبلی فعلی نیز در تاریخچه حفظ شد.',
            'current_version' => $result['current_version'],
            'asset' => $this->assetPayload($result['asset'], $library),
        ]);
    }


    public function deleteVersion(
        Request $request,
        string $library,
        int|string $assetId,
        int|string $versionId,
        CurrentAccount $accounts,
        DeleteMediaAssetVersion $deleteVersion,
    ): JsonResponse {
        $userId = $this->identity($request, $accounts);
        $library = $this->library($library);
        $result = $deleteVersion->execute(
            $library,
            $userId,
            (int) $assetId,
            (int) $versionId,
            (string) $request->attributes->get('request_id', ''),
        );

        if ($result['status'] === 'asset_missing') {

            return $this->failure('ASSET_NOT_FOUND', 'فایل موردنظر پیدا نشد یا در دسترس نیست.', 404);
        }

        if ($result['status'] === 'version_missing') {

            return $this->failure('VERSION_NOT_FOUND', 'نسخه موردنظر پیدا نشد.', 404);
        }

        if ($result['status'] === 'file_missing') {

            return $this->failure('ASSET_FILE_MISSING', 'فایل نسخه در دسترس نیست؛ حذف انجام نشد.', 409);
        }

        if ($result['status'] === 'checksum_mismatch') {

            return $this->failure('VERSION_CHECKSUM_MISMATCH', 'سلامت فایل نسخه تأیید نشد؛ حذف انجام نشد.', 409);
        }

        if ($result['status'] === 'last_valid') {

            return $this->failure('VERSION_DELETE_LAST_VALID', 'حداقل یک نسخه تاریخی معتبر باید باقی بماند.', 409);
        }

        return response()->json([
            'message' => 'نسخه برای حذف زمان‌بندی شد و تا ۳۰ روز در مخزن باقی می‌ماند.',
            'version_id' => (int) $versionId,
            'purge_after' => $result['purge_after'] ?? null,
            'retention_days' => 30,
        ], 202);
    }
}
