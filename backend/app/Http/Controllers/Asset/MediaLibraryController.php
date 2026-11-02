<?php

declare(strict_types=1);

namespace App\Http\Controllers\Asset;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Modules\Asset\Application\Services\MediaUsageAltService;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaAsset;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaFolder;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaUsage;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaAsset;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaFolder;
use Modules\Identity\Application\Account\CurrentAccount;
use stdClass;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class MediaLibraryController extends Controller
{
    private const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/bmp', 'image/gif'];

    private const MIME_EXTENSIONS = [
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

    public function index(Request $request, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($request);

        $query = $this->assets($library, $tenantId, $userId);
        $filters = $request->validate([
            'q' => ['sometimes', 'string', 'max:160'],
            'type' => ['sometimes', 'in:image,video,audio,document,font,other'],
            'folder_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'sort' => ['sometimes', 'in:created_at,name,size'],
            'direction' => ['sometimes', 'in:asc,desc'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'with_deleted' => ['sometimes', 'boolean'],
        ]);

        if (($filters['with_deleted'] ?? false) === true) {
            $query->withTrashed();
        }
        if (isset($filters['q']) && trim($filters['q']) !== '') {
            $query->where('original_name', 'like', '%'.addcslashes(trim($filters['q']), '%_\\').'%');
        }
        if (isset($filters['folder_id'])) {
            $query->where('folder_id', $filters['folder_id']);
        }
        if (isset($filters['from'])) {
            $query->whereDate('created_at', '>=', $filters['from']);
        }
        if (isset($filters['to'])) {
            $query->whereDate('created_at', '<=', $filters['to']);
        }
        if (isset($filters['type'])) {
            $mimes = match ($filters['type']) {
                'image' => ['image/%'],
                'video' => ['video/%'],
                'audio' => ['audio/%'],
                'document' => ['application/pdf', 'text/plain', 'text/csv', 'application/msword'],
                'font' => ['font/%', 'application/x-font-%'],
                default => [],
            };
            if ($filters['type'] === 'other') {
                $query->whereNot(function (EloquentBuilder $builder): void {
                    foreach (['image/%', 'video/%', 'audio/%', 'font/%'] as $pattern) {
                        $builder->orWhere('mime_type', 'like', $pattern);
                    }
                });
            } else {
                $query->where(function (EloquentBuilder $builder) use ($mimes): void {
                    foreach ($mimes as $mime) {
                        str_contains($mime, '%')
                            ? $builder->orWhere('mime_type', 'like', $mime)
                            : $builder->orWhere('mime_type', $mime);
                    }
                });
            }
        }

        $sort = match ($filters['sort'] ?? 'created_at') {
            'name' => 'original_name',
            'size' => 'byte_size',
            default => 'created_at',
        };
        $assets = $query->orderBy($sort, $filters['direction'] ?? 'desc')
            ->orderBy('id', 'desc')
            ->paginate((int) ($filters['per_page'] ?? 30))
            ->through(fn ($asset): array => $this->assetPayload($asset, $library));

        return response()->json(['message' => 'فهرست فایل‌ها دریافت شد.', 'assets' => $assets]);
    }

    public function upload(Request $request, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($request);
        $validated = $request->validate([
            'file' => ['required', 'file'],
            'folder_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'alt' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'context_type' => ['sometimes', 'nullable', 'in:class'],
            'context_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'avatar' => ['sometimes', 'boolean'],
        ]);

        $file = $request->file('file');
        if ($file === null || ! $file->isValid()) {
            return $this->failure('UPLOAD_INVALID', 'فایل بارگذاری‌شده معتبر نیست.', 422);
        }

        $requestKey = trim((string) $request->header('Idempotency-Key'));
        if ($requestKey !== '' && ! preg_match('/^[A-Za-z0-9._:-]{8,80}$/', $requestKey)) {
            return $this->failure('IDEMPOTENCY_KEY_INVALID', 'درخواست بارگذاری معتبر نیست.', 422);
        }

        $existingByKey = $requestKey === '' ? null : $this->assets($library, $tenantId, $userId)
            ->where('upload_key', $requestKey)->first();
        if ($existingByKey !== null) {
            return response()->json([
                'message' => 'فایل با موفقیت بارگذاری شد.',
                'duplicate' => true,
                'asset' => $this->assetPayload($existingByKey, $library),
            ], 200);
        }

        $settings = $this->getOrCreateSettings($tenantId);
        $isAvatar = ($validated['avatar'] ?? false) === true;
        $maxBytes = $isAvatar ? (int) $settings->max_avatar_bytes : (int) $settings->max_file_bytes;
        if ($file->getSize() > $maxBytes) {
            return $this->failure('FILE_TOO_LARGE', 'حجم فایل از حداکثر مجاز بیشتر است.', 413);
        }

        $folderId = $validated['folder_id'] ?? null;
        if ($folderId !== null && ! $this->folder($library, $tenantId, $userId, (int) $folderId)) {
            return $this->failure('FOLDER_NOT_FOUND', 'پوشه موردنظر پیدا نشد.', 404);
        }

        $sourcePath = $file->getRealPath();
        if (! is_string($sourcePath) || ! is_file($sourcePath)) {
            return $this->failure('UPLOAD_INVALID', 'فایل بارگذاری‌شده معتبر نیست.', 422);
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $sourceMime = $finfo->file($sourcePath);
        if (! is_string($sourceMime) || $sourceMime === '' || $sourceMime === 'application/octet-stream') {
            return $this->failure('FILE_TYPE_NOT_ALLOWED', 'فرمت این فایل پشتیبانی نمی‌شود.', 415);
        }

        if ($sourceMime === 'image/svg+xml' || str_contains($sourceMime, 'javascript') || str_contains($sourceMime, 'x-php')) {
            return $this->failure('FILE_REJECTED_SECURITY', 'این فایل به دلایل امنیتی پذیرفته نشد.', 415);
        }

        $mappedExtension = self::MIME_EXTENSIONS[$sourceMime] ?? null;
        if ($mappedExtension === null) {
            return $this->failure('FILE_TYPE_NOT_ALLOWED', 'فرمت این فایل پشتیبانی نمی‌شود.', 415);
        }

        $isImage = in_array($sourceMime, self::IMAGE_MIMES, true);
        $sourceExtension = strtolower($file->guessExtension() ?: $mappedExtension);
        $sourceContents = file_get_contents($sourcePath);
        if (! is_string($sourceContents)) {
            return $this->failure('FILE_PROCESSING_FAILED', 'خواندن فایل انجام نشد؛ لطفاً دوباره تلاش کنید.', 422);
        }

        $width = null;
        $height = null;
        $webpContents = null;
        $isAnimatedGif = false;
        $outputMime = $sourceMime;
        $outputExtension = $mappedExtension;

        try {
            $isAnimatedGif = $sourceMime === 'image/gif' && $this->isAnimatedGif($sourcePath);

            if ($isImage) {
                $dimensions = @getimagesize($sourcePath);
                if ($dimensions === false) {
                    return $this->failure('FILE_CORRUPTED', 'فایل قابل پردازش نیست.', 422);
                }

                $width = (int) $dimensions[0];
                $height = (int) $dimensions[1];
                if ($width < 1 || $height < 1 || $width > (int) $settings->max_image_width || $height > (int) $settings->max_image_height) {
                    return $this->failure('IMAGE_DIMENSIONS_EXCEEDED', 'ابعاد تصویر از حداکثر مجاز بیشتر است.', 422);
                }

                if ($isAnimatedGif) {
                    [$webpContents, $width, $height] = $this->convertAnimatedGifToWebp(
                        $sourcePath,
                        (int) $settings->max_image_width,
                        (int) $settings->max_image_height,
                        (int) $settings->webp_quality,
                    );
                } else {
                    $manager = new ImageManager(new Driver);
                    $image = $manager->read($sourcePath)->scaleDown(
                        width: (int) $settings->max_image_width,
                        height: (int) $settings->max_image_height,
                    );
                    $webpContents = $image->toWebp((int) $settings->webp_quality)->toString();
                    $width = $image->width();
                    $height = $image->height();
                }

                $outputMime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($webpContents);
                if ($outputMime !== 'image/webp' || substr($webpContents, 0, 4) !== 'RIFF' || substr($webpContents, 8, 4) !== 'WEBP') {
                    return $this->failure('IMAGE_PROCESSING_FAILED', 'تبدیل تصویر به WebP کامل نشد؛ لطفاً دوباره تلاش کنید.', 422);
                }

                if ($isAnimatedGif && ! $this->isAnimatedWebp($webpContents)) {
                    return $this->failure('IMAGE_ANIMATION_LOST', 'حفظ فریم‌های تصویر متحرک انجام نشد؛ فایل اصلی بدون تغییر باقی ماند.', 422);
                }

                $outputExtension = 'webp';
            }
        } catch (Throwable $exception) {
            Log::warning('Media upload processing failed.', [
                'request_id' => $request->attributes->get('request_id'),
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            return $this->failure(
                'FILE_PROCESSING_FAILED',
                app()->environment('testing') ? $exception::class.': '.$exception->getMessage() : 'پردازش فایل انجام نشد؛ لطفاً دوباره تلاش کنید.',
                422,
            );
        }

        $checksum = hash('sha256', $sourceContents);
        $duplicateChecksums = [$checksum];
        if ($webpContents !== null) {
            $duplicateChecksums[] = hash('sha256', $webpContents);
        }
        $basePath = $isAvatar
            ? "user-media/{$tenantId}/{$userId}/avatars"
            : ($library === 'site' ? "site-media/{$tenantId}" : "user-media/{$tenantId}/{$userId}");
        $storagePath = $basePath.'/'.now()->format('Y/m').'/originals/'.Str::random(40).'.'.$sourceExtension;
        $storedPaths = [];

        try {
            /** @var array{asset: SiteMediaAsset|UserMediaAsset, duplicate: bool} $result */
            $result = DB::transaction(function () use (
                $library,
                $tenantId,
                $userId,
                $folderId,
                $file,
                $sourceMime,
                $sourceExtension,
                $sourceContents,
                $checksum,
                $width,
                $height,
                $webpContents,
                $outputMime,
                $outputExtension,
                $storagePath,
                $basePath,
                $requestKey,
                $validated,
                $isAvatar,
                $settings,
                $request,
                $duplicateChecksums,
                &$storedPaths,
            ): array {
                DB::table('media_library_settings')->where('tenant_id', $tenantId)->lockForUpdate()->first();

                $duplicate = $this->assets($library, $tenantId, $userId)
                    ->whereIn('checksum_sha256', $duplicateChecksums)
                    ->where('processing_status', 'ready')
                    ->first();

                if ($duplicate !== null) {
                    $this->recordAudit($library, $tenantId, $userId, (int) $duplicate->id, $duplicate->folder_id, 'asset.duplicate_reused', $request, [
                        'checksum_sha256' => $checksum,
                        'requested_folder_id' => $folderId,
                    ]);

                    return ['asset' => $duplicate, 'duplicate' => true];
                }

                if (! Storage::disk('media_private')->put($storagePath, $sourceContents)
                    || ! Storage::disk('media_private')->exists($storagePath)) {
                    throw new \RuntimeException('Original media could not be stored and verified.');
                }
                $storedPaths[] = $storagePath;

                $attributes = [
                    'tenant_id' => $tenantId,
                    'folder_id' => $folderId,
                    'original_name' => mb_substr(basename((string) $file->getClientOriginalName()), 0, 255),
                    'mime_type' => $outputMime,
                    'extension' => $outputExtension,
                    'byte_size' => strlen($sourceContents),
                    'checksum_sha256' => $checksum,
                    'width' => $width,
                    'height' => $height,
                    'storage_disk' => 'media_private',
                    'original_path' => $storagePath,
                    'processing_status' => 'ready',
                    'upload_key' => $requestKey !== '' ? $requestKey : null,
                    'metadata' => [
                        'alt' => trim((string) ($validated['alt'] ?? '')),
                        'is_avatar' => $isAvatar,
                        'context_type' => $validated['context_type'] ?? null,
                        'context_id' => $validated['context_id'] ?? null,
                        'source_mime_type' => $sourceMime,
                        'source_extension' => $sourceExtension,
                        'webp_quality' => $webpContents !== null ? (int) $settings->webp_quality : null,
                    ],
                ];

                if ($library === 'site') {
                    $attributes['uploaded_by_user_id'] = $userId;
                    $asset = SiteMediaAsset::query()->create($attributes);
                } else {
                    $attributes['owner_user_id'] = $userId;
                    $asset = UserMediaAsset::query()->create($attributes);
                }

                if ($webpContents !== null) {
                    $derivativePath = $basePath.'/derivatives/'.$asset->id.'/original.webp';
                    if (! Storage::disk('media_private')->put($derivativePath, $webpContents)
                        || ! Storage::disk('media_private')->exists($derivativePath)) {
                        throw new \RuntimeException('WebP derivative could not be stored and verified.');
                    }
                    $storedPaths[] = $derivativePath;

                    $derivative = [
                        'tenant_id' => $tenantId,
                        'asset_id' => $asset->id,
                        'version_id' => null,
                        'variant' => 'webp',
                        'mime_type' => 'image/webp',
                        'width' => $width,
                        'height' => $height,
                        'storage_disk' => 'media_private',
                        'storage_path' => $derivativePath,
                        'checksum_sha256' => hash('sha256', $webpContents),
                        'watermark_preset_key' => null,
                        'status' => 'ready',
                        'created_at' => now(),
                    ];
                    if ($library === 'user') {
                        $derivative['owner_user_id'] = $userId;
                        DB::table('user_media_derivatives')->insert($derivative);
                    } else {
                        DB::table('site_media_derivatives')->insert($derivative);
                    }

                    $asset->forceFill(['processing_status' => 'ready'])->save();
                }

                $audit = [
                    'source_mime_type' => $sourceMime,
                    'mime_type' => $outputMime,
                    'source_byte_size' => strlen($sourceContents),
                    'webp_byte_size' => $webpContents === null ? null : strlen($webpContents),
                ];
                $this->recordAudit($library, $tenantId, $userId, (int) $asset->id, $folderId, 'asset.uploaded', $request, $audit);

                return ['asset' => $asset->fresh() ?? $asset, 'duplicate' => false];
            });
        } catch (Throwable $exception) {
            foreach (array_unique($storedPaths) as $storedPath) {
                Storage::disk('media_private')->delete($storedPath);
            }
            Log::error('Media upload persistence failed.', [
                'request_id' => $request->attributes->get('request_id'),
                'exception' => $exception::class,
            ]);

            return $this->failure('FILE_SAVE_FAILED', 'ذخیره فایل با مشکل مواجه شد؛ دوباره تلاش کنید.', 500);
        }

        return response()->json([
            'message' => 'فایل با موفقیت بارگذاری شد.',
            'duplicate' => $result['duplicate'],
            'asset' => $this->assetPayload($result['asset'], $library),
        ], $result['duplicate'] ? 200 : 201);
    }

    public function download(Request $request, string $library, int|string $assetId, CurrentAccount $accounts): StreamedResponse|JsonResponse
    {
        $assetId = (int) $assetId;
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($library);
        $asset = $this->assets($library, $tenantId, $userId)->find($assetId);
        if ($asset === null || $asset->processing_status !== 'ready') {
            return $this->failure('ASSET_NOT_FOUND', 'فایل موردنظر پیدا نشد یا در دسترس نیست.', 404);
        }

        $downloadPath = (string) $asset->original_path;
        $downloadMime = (string) $asset->mime_type;
        $downloadName = basename($downloadPath);
        $sourceMime = (string) ($asset->metadata['source_mime_type'] ?? $asset->mime_type);

        if (str_starts_with($sourceMime, 'image/')) {
            $derivativeTable = $library === 'site' ? 'site_media_derivatives' : 'user_media_derivatives';
            $derivativeQuery = DB::table($derivativeTable)
                ->where('tenant_id', $tenantId)
                ->where('asset_id', $assetId)
                ->where('variant', 'webp')
                ->where('status', 'ready');
            if ($library === 'user') {
                $derivativeQuery->where('owner_user_id', $userId);
            }
            $derivative = $derivativeQuery->orderByDesc('created_at')->first();
            if ($derivative === null) {
                if ($asset->mime_type !== 'image/webp') {
                    return $this->failure('ASSET_DERIVATIVE_MISSING', 'نسخه WebP تصویر در دسترس نیست.', 409);
                }
                $downloadMime = 'image/webp';
                $downloadName = pathinfo((string) $asset->original_name, PATHINFO_FILENAME).'.webp';
            } else {
                $downloadPath = (string) $derivative->storage_path;
                $downloadMime = 'image/webp';
                $downloadName = pathinfo((string) $asset->original_name, PATHINFO_FILENAME).'.webp';
            }
        }

        $disk = Storage::disk('media_private');
        if (! $disk->exists($downloadPath)) {
            return $this->failure('ASSET_FILE_MISSING', 'فایل ذخیره‌شده در دسترس نیست.', 404);
        }

        $this->recordAudit($library, $tenantId, $userId, $assetId, null, 'asset.downloaded', $request, [
            'delivery_mime_type' => $downloadMime,
        ]);

        return response()->streamDownload(
            static function () use ($disk, $downloadPath): void {
                $stream = $disk->readStream($downloadPath);
                if (is_resource($stream)) {
                    fpassthru($stream);
                    fclose($stream);
                }
            },
            $downloadName,
            ['Content-Type' => $downloadMime, 'X-Content-Type-Options' => 'nosniff'],
        );
    }

    public function usageHistory(
        Request $request,
        string $library,
        int|string $assetId,
        CurrentAccount $accounts,
        MediaUsageAltService $altText,
    ): JsonResponse {
        [$tenantId] = $this->identity($request, $accounts);
        abort_unless($this->library($library) === 'site', 404);

        return response()->json($altText->history($tenantId, (int) $assetId));
    }

    public function saveUsageAlt(
        Request $request,
        string $library,
        int|string $assetId,
        CurrentAccount $accounts,
        MediaUsageAltService $altText,
    ): JsonResponse {
        [$tenantId, $userId] = $this->identity($request, $accounts);
        abort_unless($this->library($library) === 'site', 404);
        $validated = $request->validate([
            'content_type' => ['required', 'string', 'in:content_page'],
            'content_id' => ['required', 'integer', 'min:1'],
            'usage_key' => ['sometimes', 'string', 'max:100'],
            'alt_mode' => ['required', 'string', 'in:previous,h1,manual'],
            'previous_usage_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'alt' => ['required_if:alt_mode,manual', 'nullable', 'string', 'max:2000'],
        ]);

        return response()->json(['usage' => $altText->save(
            $tenantId,
            $userId,
            (int) $assetId,
            $validated['content_type'],
            (int) $validated['content_id'],
            (string) ($validated['usage_key'] ?? 'body'),
            $validated['alt_mode'],
            isset($validated['previous_usage_id']) ? (int) $validated['previous_usage_id'] : null,
            isset($validated['alt']) ? (string) $validated['alt'] : null,
            $request->attributes->get('request_id'),
        )]);
    }

    public function update(Request $request, string $library, int|string $assetId, CurrentAccount $accounts): JsonResponse
    {
        $assetId = (int) $assetId;
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($library);
        $validated = $request->validate([
            'alt' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'folder_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'original_name' => ['sometimes', 'string', 'max:255'],
        ]);
        $asset = $this->assets($library, $tenantId, $userId)->find($assetId);
        if ($asset === null) {
            return $this->failure('ASSET_NOT_FOUND', 'فایل موردنظر پیدا نشد یا قبلاً حذف شده است.', 404);
        }
        if (array_key_exists('folder_id', $validated) && $validated['folder_id'] !== null
            && ! $this->folder($library, $tenantId, $userId, (int) $validated['folder_id'])) {
            return $this->failure('FOLDER_NOT_FOUND', 'پوشه موردنظر پیدا نشد.', 404);
        }

        $metadata = $asset->metadata ?? [];
        if (array_key_exists('alt', $validated)) {
            $metadata['alt'] = trim((string) $validated['alt']);
        }
        $asset->metadata = $metadata;
        if (array_key_exists('folder_id', $validated)) {
            $asset->folder_id = $validated['folder_id'];
        }
        if (array_key_exists('original_name', $validated)) {
            $asset->original_name = basename($validated['original_name']);
        }
        $asset->save();
        $this->recordAudit($library, $tenantId, $userId, $assetId, null, 'asset.updated', $request, [
            'changed_fields' => array_keys($validated),
        ]);

        return response()->json(['message' => 'تغییرات فایل با موفقیت ذخیره شد.', 'asset' => $this->assetPayload($asset, $library)]);
    }

    public function destroy(Request $request, string $library, int|string $assetId, CurrentAccount $accounts): JsonResponse
    {
        $assetId = (int) $assetId;
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($library);
        $asset = $this->assets($library, $tenantId, $userId)->find($assetId);
        if ($asset === null) {
            return $this->failure('ASSET_NOT_FOUND', 'فایل موردنظر پیدا نشد یا قبلاً حذف شده است.', 404);
        }
        if (($asset->metadata['is_system'] ?? false) === true) {
            return $this->failure('ASSET_SYSTEM_PROTECTED', 'امکان حذف این فایل وجود ندارد؛ فایل موردنیاز سیستم است.', 409);
        }
        if ($library === 'site' && SiteMediaUsage::query()->where('tenant_id', $tenantId)->where('asset_id', $assetId)->exists()) {
            $usages = SiteMediaUsage::query()->where('tenant_id', $tenantId)->where('asset_id', $assetId)->count();

            return response()->json([
                'error' => [
                    'code' => 'ASSET_IN_USE',
                    'message' => 'امکان حذف وجود ندارد؛ این فایل در محتوای دیگری استفاده شده است.',
                    'usage_count' => $usages,
                    'request_id' => $request->attributes->get('request_id'),
                ],
            ], 409);
        }
        $asset->delete();
        $this->recordAudit($library, $tenantId, $userId, $assetId, null, 'asset.deleted', $request);

        return response()->json(['message' => 'فایل با موفقیت حذف شد.']);
    }

    public function restore(Request $request, string $library, int|string $assetId, CurrentAccount $accounts): JsonResponse
    {
        $assetId = (int) $assetId;
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($library);
        $asset = $this->assets($library, $tenantId, $userId)->withTrashed()->find($assetId);
        if ($asset === null || ! $asset->trashed()) {
            return $this->failure('ASSET_NOT_FOUND', 'فایل حذف‌شده پیدا نشد.', 404);
        }
        if (! Storage::disk('media_private')->exists($asset->original_path)) {
            return $this->failure('ASSET_FILE_MISSING', 'فایل ذخیره‌شده در دسترس نیست و بازیابی انجام نشد.', 409);
        }

        $sourceMime = (string) ($asset->metadata['source_mime_type'] ?? $asset->mime_type);
        if (str_starts_with($sourceMime, 'image/')) {
            $derivativeTable = $library === 'site' ? 'site_media_derivatives' : 'user_media_derivatives';
            $derivativeQuery = DB::table($derivativeTable)
                ->where('tenant_id', $tenantId)
                ->where('asset_id', $assetId)
                ->where('variant', 'webp')
                ->where('status', 'ready');
            if ($library === 'user') {
                $derivativeQuery->where('owner_user_id', $userId);
            }
            $derivative = $derivativeQuery->first();
            if ($derivative === null) {
                if ($asset->mime_type !== 'image/webp') {
                    return $this->failure('ASSET_DERIVATIVE_MISSING', 'نسخه WebP تصویر در دسترس نیست و بازیابی انجام نشد.', 409);
                }
            } elseif (! Storage::disk('media_private')->exists((string) $derivative->storage_path)) {
                return $this->failure('ASSET_DERIVATIVE_MISSING', 'نسخه WebP تصویر در دسترس نیست و بازیابی انجام نشد.', 409);
            }
        }

        $asset->restore();
        $this->recordAudit($library, $tenantId, $userId, $assetId, null, 'asset.restored', $request);

        return response()->json(['message' => 'فایل با موفقیت بازیابی شد.', 'asset' => $this->assetPayload($asset, $library)]);
    }

    public function folders(Request $request, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($request);
        $folders = $library === 'site'
            ? SiteMediaFolder::query()->where('tenant_id', $tenantId)->orderBy('sort_order')->orderBy('name')->get()
            : UserMediaFolder::query()->where('tenant_id', $tenantId)->where('owner_user_id', $userId)->orderBy('sort_order')->orderBy('name')->get();

        return response()->json(['folders' => $folders]);
    }

    public function createFolder(Request $request, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($request);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'parent_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'context_type' => ['sometimes', 'nullable', 'in:class'],
            'context_id' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
        $parentId = $validated['parent_id'] ?? null;
        if ($parentId !== null && ! $this->folder($library, $tenantId, $userId, (int) $parentId)) {
            return $this->failure('FOLDER_NOT_FOUND', 'پوشه والد پیدا نشد.', 404);
        }
        $name = trim($validated['name']);
        $slug = Str::slug($name).'-'.Str::lower(Str::random(6));
        $attributes = [
            'tenant_id' => $tenantId,
            'parent_id' => $parentId,
            'name' => $name,
            'slug' => $slug,
            'context_type' => $validated['context_type'] ?? null,
            'context_id' => $validated['context_id'] ?? null,
        ];
        if ($library === 'site') {
            $folder = SiteMediaFolder::query()->create($attributes);
        } else {
            $attributes['owner_user_id'] = $userId;
            $folder = UserMediaFolder::query()->create($attributes);
        }
        $this->recordAudit($library, $tenantId, $userId, null, (int) $folder->id, 'folder.created', $request, [
            'name' => $name,
        ]);

        return response()->json(['message' => 'پوشه با موفقیت ایجاد شد.', 'folder' => $folder], 201);
    }

    public function deleteFolder(Request $request, string $library, int|string $folderId, CurrentAccount $accounts): JsonResponse
    {
        $folderId = (int) $folderId;
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($library);
        $folder = $this->folder($library, $tenantId, $userId, $folderId);
        if ($folder === null) {
            return $this->failure('FOLDER_NOT_FOUND', 'پوشه موردنظر پیدا نشد.', 404);
        }
        if ($folder->is_system) {
            return $this->failure('FOLDER_SYSTEM_PROTECTED', 'امکان حذف پوشه سیستمی وجود ندارد.', 409);
        }
        $hasAssets = $this->assets($library, $tenantId, $userId)->where('folder_id', $folderId)->exists();
        $hasChildren = $library === 'site'
            ? SiteMediaFolder::query()->where('tenant_id', $tenantId)->where('parent_id', $folderId)->exists()
            : UserMediaFolder::query()->where('tenant_id', $tenantId)->where('owner_user_id', $userId)->where('parent_id', $folderId)->exists();
        if ($hasAssets || $hasChildren) {
            return $this->failure('FOLDER_NOT_EMPTY', 'ابتدا فایل‌ها و زیرپوشه‌های این پوشه را تعیین تکلیف کنید.', 409);
        }
        $folder->delete();
        $this->recordAudit($library, $tenantId, $userId, null, $folderId, 'folder.deleted', $request, [
            'name' => $folder->name,
        ]);

        return response()->json(['message' => 'پوشه با موفقیت حذف شد.']);
    }

    public function settings(Request $request, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId] = $this->identity($request, $accounts);
        $settings = $this->getOrCreateSettings($tenantId);

        return response()->json(['settings' => [
            'max_file_bytes' => (int) $settings->max_file_bytes,
            'max_avatar_bytes' => (int) $settings->max_avatar_bytes,
            'max_image_width' => (int) $settings->max_image_width,
            'max_image_height' => (int) $settings->max_image_height,
            'webp_quality' => (int) $settings->webp_quality,
            'storage_quota_bytes' => (int) $settings->storage_quota_bytes,
        ]]);
    }

    public function updateSettings(Request $request, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $validated = $request->validate([
            'max_file_bytes' => ['sometimes', 'integer', 'min:1024', 'max:104857600'],
            'max_avatar_bytes' => ['sometimes', 'integer', 'min:1024', 'max:10485760'],
            'max_image_width' => ['sometimes', 'integer', 'min:64', 'max:12000'],
            'max_image_height' => ['sometimes', 'integer', 'min:64', 'max:12000'],
            'webp_quality' => ['sometimes', 'integer', 'min:50', 'max:95'],
            'storage_quota_bytes' => ['sometimes', 'integer', 'min:1048576', 'max:1099511627776'],
        ]);
        DB::table('media_library_settings')->updateOrInsert(
            ['tenant_id' => $tenantId],
            [...$validated, 'updated_at' => now(), 'created_at' => now()],
        );
        $this->recordAudit($this->library($request), $tenantId, $userId, null, null, 'media.settings.updated', $request, [
            'changed_fields' => array_keys($validated),
        ]);

        return response()->json(['message' => 'تنظیمات گالری با موفقیت ذخیره شد.', 'settings' => $this->getOrCreateSettings($tenantId)]);
    }

    /** @return array{string, int} */
    private function identity(Request $request, CurrentAccount $accounts): array
    {
        $user = $request->user();
        abort_if($user === null, 401);
        $account = $accounts->forUser((int) $user->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return [(string) $account->tenant_id, (int) $user->getAuthIdentifier()];
    }

    private function library(Request|string $request): string
    {
        $library = $request instanceof Request
            ? (string) $request->route('library', 'site')
            : $request;
        abort_unless(in_array($library, ['site', 'user'], true), 404);

        return $library;
    }

    /** @return EloquentBuilder<SiteMediaAsset>|EloquentBuilder<UserMediaAsset> */
    private function assets(string $library, string $tenantId, int $userId): EloquentBuilder
    {
        return $library === 'site'
            ? SiteMediaAsset::query()->where('tenant_id', $tenantId)
            : UserMediaAsset::query()->where('tenant_id', $tenantId)->where('owner_user_id', $userId);
    }

    private function folder(string $library, string $tenantId, int $userId, int $folderId): SiteMediaFolder|UserMediaFolder|null
    {
        return $library === 'site'
            ? SiteMediaFolder::query()->where('tenant_id', $tenantId)->find($folderId)
            : UserMediaFolder::query()->where('tenant_id', $tenantId)->where('owner_user_id', $userId)->find($folderId);
    }

    private function isAnimatedGif(string $path): bool
    {
        if (! class_exists(\Imagick::class)) {
            throw new \RuntimeException('Imagick with animated WebP support is required for animated GIF conversion.');
        }

        $image = new \Imagick($path);

        try {
            return $image->getNumberImages() > 1;
        } finally {
            $image->clear();
            $image->destroy();
        }
    }

    /**
     * @return array{0: string, 1: int, 2: int}
     */
    private function convertAnimatedGifToWebp(string $path, int $maxWidth, int $maxHeight, int $quality): array
    {
        if (! class_exists(\Imagick::class)) {
            throw new \RuntimeException('Imagick with animated WebP support is required for animated GIF conversion.');
        }

        $source = new \Imagick($path);
        $frames = null;
        $coalesced = null;
        $webpPath = null;

        try {
            $iterations = $source->getImageIterations();
            $coalesced = $source->coalesceImages();
            $frames = new \Imagick;
            $width = 0;
            $height = 0;

            foreach ($coalesced as $frame) {
                $frame = clone $frame;
                $frame->thumbnailImage($maxWidth, $maxHeight, true, true);
                $frame->setImageFormat('webp');
                $frame->setImageCompressionQuality($quality);
                $frame->setImageDelay($frame->getImageDelay());
                $frame->setImageDispose(\Imagick::DISPOSE_NONE);
                $frame->setImagePage(0, 0, 0, 0);
                $frames->addImage($frame);
                $width = max($width, $frame->getImageWidth());
                $height = max($height, $frame->getImageHeight());
                $frame->clear();
                $frame->destroy();
            }

            if ($frames->getNumberImages() !== $source->getNumberImages()) {
                throw new \RuntimeException('Animated GIF frame count changed during conversion.');
            }

            $frames->setImageFormat('webp');
            $frames->setImageIterations($iterations);
            $frames->setOption('webp:method', '6');
            $webpPath = tempnam(sys_get_temp_dir(), 'arshida-webp-');
            if (! is_string($webpPath)) {
                throw new \RuntimeException('A temporary WebP output file could not be created.');
            }
            $frames->writeImages('webp:'.$webpPath, true);
            $webp = file_get_contents($webpPath);
            unlink($webpPath);
            $webpPath = null;
            if (! is_string($webp)) {
                throw new \RuntimeException('The animated WebP output could not be read.');
            }

            if (! $this->isAnimatedWebp($webp) || substr_count($webp, 'ANMF') !== $source->getNumberImages()) {
                throw new \RuntimeException('ImageMagick did not preserve every animated GIF frame in WebP.');
            }

            return [$webp, $width, $height];
        } finally {
            if ($frames instanceof \Imagick) {
                $frames->clear();
                $frames->destroy();
            }
            if ($coalesced instanceof \Imagick) {
                $coalesced->clear();
                $coalesced->destroy();
            }
            $source->clear();
            $source->destroy();
        }
    }

    private function isAnimatedWebp(string $contents): bool
    {
        return substr_count($contents, 'ANMF') > 1 && str_contains($contents, 'ANIM');
    }

    private function getOrCreateSettings(string $tenantId): stdClass
    {
        DB::table('media_library_settings')->insertOrIgnore([
            'tenant_id' => $tenantId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('media_library_settings')->where('tenant_id', $tenantId)->first()
            ?? throw new \RuntimeException('Media library settings could not be initialized.');
    }

    /** @return array<string, mixed> */
    private function assetPayload(SiteMediaAsset|UserMediaAsset $asset, string $library): array
    {
        return [
            'id' => $asset->id,
            'name' => $asset->original_name,
            'mime_type' => $asset->mime_type,
            'extension' => $asset->extension,
            'size' => $asset->byte_size,
            'width' => $asset->width,
            'height' => $asset->height,
            'folder_id' => $asset->folder_id,
            'alt' => $asset->metadata['alt'] ?? '',
            'status' => $asset->processing_status,
            'created_at' => $asset->created_at,
            'download_path' => route('media.assets.download', ['library' => $library, 'assetId' => $asset->id]),
            'deleted_at' => $asset->deleted_at,
        ];
    }

    /** @param array<string, mixed> $metadata */
    private function recordAudit(
        string $library,
        string $tenantId,
        int $userId,
        ?int $assetId,
        ?int $folderId,
        string $action,
        Request $request,
        array $metadata = [],
    ): void {
        $event = [
            'tenant_id' => $tenantId,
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

        $event['owner_user_id'] = $userId;
        DB::table('user_media_audit_events')->insert($event);
    }

    private function failure(string $code, string $message, int $status): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => $code,
                'message' => $message,
                'request_id' => request()->attributes->get('request_id'),
            ],
        ], $status);
    }
}
