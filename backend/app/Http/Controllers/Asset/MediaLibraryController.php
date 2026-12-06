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

final class MediaLibraryController extends Controller
{
    private const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/bmp', 'image/gif'];

    private const DEFAULT_DERIVATIVE_VARIANTS = [
        'full' => ['enabled' => true, 'width' => 2400, 'height' => 2400, 'quality' => 88],
        'medium' => ['enabled' => true, 'width' => 960, 'height' => 960, 'quality' => 82],
        'small' => ['enabled' => true, 'width' => 480, 'height' => 480, 'quality' => 78],
        'thumbnail_grid' => ['enabled' => true, 'width' => 320, 'height' => 320],
        'thumbnail_list' => ['enabled' => true, 'width' => 96, 'height' => 96],
    ];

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

    public function index(Request $request, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($request);

        $query = $this->assets($library, $tenantId, $userId);
        $filters = $request->validate([
            'q' => ['sometimes', 'string', 'max:160'],
            'type' => ['sometimes', 'in:image,video,audio,document,font,other'],
            'folder_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'owner' => ['sometimes', 'in:all,mine'],
            'owner_user_id' => ['sometimes', 'integer', 'min:1'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'status' => ['sometimes', 'string', 'max:40'],
            'min_size' => ['sometimes', 'integer', 'min:0'],
            'max_size' => ['sometimes', 'integer', 'min:0', 'gte:min_size'],
            'sort' => ['sometimes', 'in:created_at,name,size'],
            'direction' => ['sometimes', 'in:asc,desc'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'with_deleted' => ['sometimes', 'boolean'],
        ]);

        if ($library === 'user' && ($filters['folder_id'] ?? null) !== null) {

            return $this->failure('USER_MEDIA_FOLDERS_DISABLED', 'کتابخانه شخصی پوشه‌بندی ندارد.', 422);
        }

        if (($filters['with_deleted'] ?? false) === true) {
            $query->withTrashed();
        }

        if (isset($filters['q']) && trim($filters['q']) !== '') {
            $query->where('original_name', 'like', '%'.addcslashes(trim($filters['q']), '%_\\').'%');
        }

        if (isset($filters['folder_id'])) {
            $query->where('folder_id', $filters['folder_id']);
        }

        if ($library === 'site') {
            $ownerId = ($filters['owner'] ?? null) === 'mine'
                ? $userId
                : (isset($filters['owner_user_id']) ? (int) $filters['owner_user_id'] : null);

            if ($ownerId !== null) {
                $query->where(static function (EloquentBuilder $builder) use ($ownerId): void {
                    $builder->whereExists(static function ($lineages) use ($ownerId): void {
                        $lineages->selectRaw('1')
                            ->from('media_asset_transfer_lineages as l')
                            ->whereColumn('l.destination_asset_id', 'site_media_assets.id')
                            ->where('l.destination_library', 'site')
                            ->where('l.original_owner_user_id', $ownerId);
                    })->orWhere(static function (EloquentBuilder $direct) use ($ownerId): void {
                        $direct->where('uploaded_by_user_id', $ownerId)
                            ->whereNotExists(static function ($lineages): void {
                                $lineages->selectRaw('1')
                                    ->from('media_asset_transfer_lineages as l')
                                    ->whereColumn('l.destination_asset_id', 'site_media_assets.id')
                                    ->where('l.destination_library', 'site');
                            });
                    });
                });
            }
        }

        if (isset($filters['status'])) {
            $query->where('processing_status', $filters['status']);
        }

        if (isset($filters['min_size'])) {
            $query->where('byte_size', '>=', (int) $filters['min_size']);
        }

        if (isset($filters['max_size'])) {
            $query->where('byte_size', '<=', (int) $filters['max_size']);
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
                'document' => [
                    'application/pdf', 'text/plain', 'text/csv', 'application/msword',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'application/vnd.ms-excel',
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'application/vnd.ms-powerpoint',
                    'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                ],
                'font' => ['font/%', 'application/x-font-%'],
                default => [],
            };

            if ($filters['type'] === 'other') {
                $query->whereNot(function (EloquentBuilder $builder): void {

                    foreach (['image/%', 'video/%', 'audio/%', 'font/%'] as $pattern) {
                        $builder->orWhere('mime_type', 'like', $pattern);
                    }
                    $builder->orWhereIn('mime_type', [
                        'application/pdf', 'text/plain', 'text/csv', 'application/msword',
                        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                        'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'application/vnd.ms-powerpoint',
                        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                    ]);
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
            ->paginate((int) ($filters['per_page'] ?? 30));
        $ownership = $this->assetOwnershipMetadata($assets->getCollection()->all(), $library);
        $assets->setCollection($assets->getCollection()->map(
            fn ($asset): array => $this->assetPayload($asset, $library, $ownership[(int) $asset->id] ?? []),
        ));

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
            'editor_output' => ['sometimes', 'boolean'],
            'editor_source_asset_id' => ['required_if:editor_output,1', 'integer', 'min:1'],
            'editor_crop_applied' => ['required_if:editor_output,1', 'boolean'],
            'editor_crop_ratio' => ['required_if:editor_output,1', 'in:'.implode(',', MediaCropRatioPolicy::SUPPORTED)],
            'editor_crop_width' => ['required_if:editor_output,1', 'integer', 'min:1'],
            'editor_crop_height' => ['required_if:editor_output,1', 'integer', 'min:1'],
        ]);

        $file = $request->file('file');

        if ($file === null || ! $file->isValid()) {

            return $this->failure('UPLOAD_INVALID', 'فایل بارگذاری‌شده معتبر نیست.', 422);
        }

        $requestKey = trim((string) $request->header('Idempotency-Key'));

        if ($requestKey !== '' && ! preg_match('/^[A-Za-z0-9._:-]{8,80}$/', $requestKey)) {

            return $this->failure('IDEMPOTENCY_KEY_INVALID', 'درخواست بارگذاری معتبر نیست.', 422);
        }

        $settings = $this->getOrCreateSettings($tenantId, $library, $userId);
        $policyTable = $library === 'site' ? 'site_media_processing_settings' : 'user_media_processing_settings';
        $policyRow = DB::table($policyTable)->where('tenant_id', $tenantId)->first();
        $policy = $policyRow === null
            ? []
            : json_decode((string) $policyRow->configuration, true, 512, JSON_THROW_ON_ERROR);
        $policy = MediaCropRatioPolicy::normalizeConfiguration($policy);
        $isAvatar = ($validated['avatar'] ?? false) === true;

        if ($isAvatar && $library !== 'user') {

            return $this->failure('AVATAR_LIBRARY_INVALID', 'تصویر پروفایل باید در کتابخانه رسانه کاربر بارگذاری شود.', 422);
        }
        $maxBytes = $isAvatar
            ? (int) $settings->max_avatar_bytes
            : (int) $settings->max_file_bytes;

        if ($file->getSize() > $maxBytes) {

            return $this->failure(
                'FILE_TOO_LARGE',
                'حجم فایل از حداکثر مجاز بیشتر است.',
                413,
            );
        }

        $folderId = $validated['folder_id'] ?? null;

        if ($library === 'user' && $folderId !== null) {

            return $this->failure('USER_MEDIA_FOLDERS_DISABLED', 'کتابخانه شخصی پوشه‌بندی ندارد.', 422);
        }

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

        $mediaCategory = $this->mediaCategory($sourceMime);
        $mediaType = match ($mediaCategory) {
            'audios' => 'audio',
            'fonts' => 'other',
            default => $mediaCategory,
        };
        $mediaPolicy = $policy['media_types'][$mediaType] ?? [];
        $editorOutput = filter_var($validated['editor_output'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($editorOutput && ! str_starts_with($sourceMime, 'image/')) {
            return $this->failure('EDITOR_OUTPUT_INVALID', 'خروجی ویرایشگر فقط برای تصویر پذیرفته می‌شود.', 422);
        }
        if ($editorOutput) {
            $sourceAsset = $this->assets($library, $tenantId, $userId)->find((int) $validated['editor_source_asset_id']);
            if ($sourceAsset === null) {
                return $this->failure('EDITOR_SOURCE_ASSET_NOT_FOUND', 'تصویر مبدأ ویرایشگر در این کتابخانه پیدا نشد.', 404);
            }
            if ($this->isAnimatedMediaAsset($sourceAsset)) {
                return $this->failure('ANIMATED_IMAGE_EDITOR_UNSUPPORTED', 'ویرایشگر فعلی فریم‌های تصویر متحرک را حفظ نمی‌کند؛ ذخیره این خروجی برای جلوگیری از حذف انیمیشن متوقف شد.', 422);
            }
        }
        if ($editorOutput && filter_var($validated['editor_crop_applied'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && ! MediaCropRatioPolicy::allowsEditorSelection(
                $mediaPolicy['crop'] ?? [],
                (string) $validated['editor_crop_ratio'],
                (int) $validated['editor_crop_width'],
                (int) $validated['editor_crop_height'],
            )) {
            return $this->failure('MEDIA_CROP_POLICY_VIOLATION', 'محدوده برش با سیاست این کتابخانه مطابقت ندارد.', 422);
        }
        if (($mediaPolicy['enabled'] ?? true) !== true) {
            return $this->failure('MEDIA_TYPE_DISABLED', 'بارگذاری این گروه رسانه‌ای توسط مدیر سایت غیرفعال شده است.', 403);
        }
        if (($mediaPolicy['upload']['enabled'] ?? true) !== true) {
            return $this->failure('MEDIA_UPLOAD_DISABLED', 'بارگذاری این نوع رسانه در تنظیمات سایت غیرفعال است.', 403);
        }
        $mappedExtension = self::MIME_EXTENSIONS[$sourceMime] ?? null;

        if ($mappedExtension === null) {

            return $this->failure('FILE_TYPE_NOT_ALLOWED', 'فرمت این فایل پشتیبانی نمی‌شود.', 415);
        }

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

        if ($file->getSize() > $categoryLimit) {

            return $this->failure('FILE_TOO_LARGE', 'حجم فایل از حداکثر مجاز برای این دسته بیشتر است.', 413);
        }

        $isImage = in_array($sourceMime, self::IMAGE_MIMES, true);
        $sourceExtension = strtolower($file->guessExtension() ?: $mappedExtension);
        $uploadPolicy = $mediaPolicy['upload'] ?? ['enabled' => true, 'mode' => 'allow_all', 'allowed_extensions' => [], 'excluded_extensions' => $isImage && $policyRow === null ? ['svg'] : []];
        $allowedExtensions = array_map('strtolower', $uploadPolicy['allowed_extensions'] ?? []);
        $excludedExtensions = array_map('strtolower', $uploadPolicy['excluded_extensions'] ?? []);
        $extensionAllowed = ($uploadPolicy['mode'] ?? 'allow_all') === 'allow_selected'
            ? in_array($sourceExtension, $allowedExtensions, true)
            : ! in_array($sourceExtension, $excludedExtensions, true);
        if (! $extensionAllowed) {
            return $this->failure('FILE_EXTENSION_NOT_ALLOWED', 'این پسوند در سیاست بارگذاری رسانه مجاز نیست.', 415);
        }
        $conversionPolicy = $mediaPolicy['conversion'] ?? (($isImage && $policyRow === null) ? ['enabled' => true, 'mode' => 'convert', 'target_format' => 'webp', 'excluded_extensions' => ['svg']] : []);
        $conversionEnabled = ($conversionPolicy['enabled'] ?? ($isImage && $policyRow === null)) === true
            && ($conversionPolicy['mode'] ?? ($isImage ? 'convert' : 'preserve')) === 'convert';
        $conversionExcluded = in_array($sourceExtension, array_map('strtolower', $conversionPolicy['excluded_extensions'] ?? []), true);
        $shouldConvertImage = $isImage && $conversionEnabled && ! $conversionExcluded;
        $shouldConvertMedia = ! $isImage
            && in_array($mediaCategory, ['videos', 'audios', 'documents'], true)
            && $conversionEnabled
            && ! $conversionExcluded;
        $shouldConvert = $shouldConvertImage || $shouldConvertMedia;
        $sourceContents = file_get_contents($sourcePath);

        if (! is_string($sourceContents)) {

            return $this->failure('FILE_PROCESSING_FAILED', 'خواندن فایل انجام نشد؛ لطفاً دوباره تلاش کنید.', 422);
        }

        $scanFailure = $this->scanForMalware($sourcePath, $sourceContents, $library, $tenantId, $userId, $request);
        if ($scanFailure !== null) {
            return $scanFailure;
        }

        $width = null;
        $height = null;
        $processedContents = null;
        $imagePpi = null;
        $isAnimatedGif = false;
        $outputMime = $sourceMime;
        $outputExtension = $sourceExtension;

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

                [$ppiX, $ppiY] = $this->imagePpi($sourcePath, $sourceMime);
                $imagePpi = ['x' => $ppiX, 'y' => $ppiY];
                $minPpi = (int) $settings->min_image_ppi;
                $maxPpi = (int) $settings->max_image_ppi;

                if ($ppiX < $minPpi || $ppiY < $minPpi || $ppiX > $maxPpi || $ppiY > $maxPpi) {

                    return $this->failure('IMAGE_PPI_INVALID', 'وضوح چاپ تصویر باید در محدوده مجاز تنظیمات باشد.', 422);
                }

                if ($shouldConvertImage) {
                    if ($isAnimatedGif) {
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

                    if ($outputMime !== 'image/webp' || substr($processedContents, 0, 4) !== 'RIFF' || substr($processedContents, 8, 4) !== 'WEBP') {
                        throw new \RuntimeException('Image conversion did not produce a valid WebP output.');
                    }

                    if ($isAnimatedGif && ! $this->isAnimatedWebp($processedContents)) {
                        throw new \RuntimeException('Animated image conversion did not preserve every frame.');
                    }

                    $outputExtension = 'webp';
                }
            } elseif ($shouldConvertMedia) {
                $retryCount = ($mediaPolicy['error_handling']['enabled'] ?? true) === true
                    ? (int) ($mediaPolicy['error_handling']['retry_count'] ?? 0)
                    : 0;
                $converted = app(ConvertMediaFile::class)->execute(
                    $mediaCategory,
                    $sourceContents,
                    $sourceExtension,
                    (string) ($conversionPolicy['target_format'] ?? ''),
                    $retryCount,
                );
                $processedContents = $converted['contents'];
                $outputMime = $converted['mime_type'];
                $outputExtension = $converted['extension'];
            }
        } catch (Throwable $exception) {
            $failureAction = ($mediaPolicy['error_handling']['enabled'] ?? true)
                ? ($mediaPolicy['error_handling']['failure_action'] ?? 'reject_upload')
                : 'reject_upload';
            if ($shouldConvert && $failureAction === 'keep_original') {
                Log::warning('Image conversion failed; preserving the verified source file.', [
                    'request_id' => $request->attributes->get('request_id'),
                    'exception' => $exception::class,
                    'message' => $exception->getMessage(),
                ]);
                $processedContents = null;
                $outputMime = $sourceMime;
                $outputExtension = $sourceExtension;
            } else {
                Log::warning('Media upload processing failed.', [
                    'request_id' => $request->attributes->get('request_id'),
                    'exception' => $exception::class,
                    'message' => $exception->getMessage(),
                ]);

                return $this->failure('FILE_PROCESSING_FAILED', 'پردازش فایل انجام نشد؛ لطفاً دوباره تلاش کنید.', 422);
            }
        }

        $sourceChecksum = hash('sha256', $sourceContents);
        $finalContents = $processedContents ?? $sourceContents;

        if (strlen($finalContents) > min($maxBytes, $categoryLimit)) {

            return $this->failure('FILE_TOO_LARGE', 'حجم فایل پردازش‌شده از سقف تنظیم‌شده بیشتر است.', 413);
        }
        $finalChecksum = hash('sha256', $finalContents);
        $basePath = $isAvatar
            ? "user-media/{$tenantId}/{$userId}/avatars"
            : ($library === 'site' ? "site-media/{$tenantId}" : "user-media/{$tenantId}/{$userId}");
        $pathPrefix = $isAvatar ? $basePath : $basePath.'/'.$this->mediaCategory($sourceMime);

        if ((bool) $settings->use_date_path) {
            $pathPrefix .= '/'.now()->format('Y/m');
        }
        $storagePath = $pathPrefix.'/'.Str::random(40).'.'.$outputExtension;
        $storedPaths = [];

        try {
            /** @var array{asset: SiteMediaAsset|UserMediaAsset|null, duplicate: bool, idempotency_conflict: bool, asset_missing: bool, quota_exceeded: bool, settings_changed: bool} $result */
            $result = DB::transaction(function () use (
                $library,
                $tenantId,
                $userId,
                $folderId,
                $file,
                $sourceMime,
                $sourceExtension,
                $isImage,
                $isAnimatedGif,
                $sourceContents,
                $sourceChecksum,
                $finalContents,
                $processedContents,
                $finalChecksum,
                $width,
                $height,
                $imagePpi,
                $outputMime,
                $outputExtension,
                $storagePath,
                $requestKey,
                $validated,
                $isAvatar,
                $settings,
                $mediaPolicy,
                $policyRow,
                $request,
                &$storedPaths,
            ): array {
                $lockedSettings = DB::table($this->settingsTable($library))
                    ->where($this->settingsScope($library, $tenantId, $userId))
                    ->lockForUpdate()
                    ->first();

                if ($lockedSettings === null) {

                    throw new \RuntimeException('Media library settings could not be locked.');
                }

                if ($this->settingsPayload($settings) !== $this->settingsPayload($lockedSettings)) {

                    return ['asset' => null, 'duplicate' => false, 'idempotency_conflict' => false, 'asset_missing' => false, 'quota_exceeded' => false, 'settings_changed' => true];
                }

                $ownerScope = $library === 'user' ? $userId : 0;

                if ($requestKey !== '') {
                    $idempotency = DB::table('media_upload_idempotencies')
                        ->where('tenant_id', $tenantId)
                        ->where('library', $library)
                        ->where('owner_scope', $ownerScope)
                        ->where('idempotency_key', $requestKey)
                        ->lockForUpdate()
                        ->first();

                    if ($idempotency !== null) {

                        if (! hash_equals((string) $idempotency->source_checksum_sha256, $sourceChecksum)) {

                            return ['asset' => null, 'duplicate' => false, 'idempotency_conflict' => true, 'asset_missing' => false, 'quota_exceeded' => false, 'settings_changed' => false];
                        }

                        $existing = $this->assets($library, $tenantId, $userId)->find((int) $idempotency->asset_id);

                        return [
                            'asset' => $existing,
                            'duplicate' => true,
                            'idempotency_conflict' => false,
                            'asset_missing' => $existing === null,
                            'quota_exceeded' => false,
                            'settings_changed' => false,
                        ];
                    }
                }

                $duplicate = $this->assets($library, $tenantId, $userId)
                    ->where('source_checksum_sha256', $sourceChecksum)
                    ->where('processing_status', 'ready')
                    ->first();

                if ($duplicate !== null) {
                    $this->recordAudit($library, $tenantId, $userId, (int) $duplicate->id, $duplicate->folder_id, 'asset.duplicate_reused', $request, [
                        'source_checksum_sha256' => $sourceChecksum,
                        'requested_folder_id' => $folderId,
                    ]);

                    if ($requestKey !== '') {
                        DB::table('media_upload_idempotencies')->insert([
                            'tenant_id' => $tenantId,
                            'library' => $library,
                            'owner_scope' => $ownerScope,
                            'idempotency_key' => $requestKey,
                            'source_checksum_sha256' => $sourceChecksum,
                            'asset_id' => $duplicate->id,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }

                    return [
                        'asset' => $duplicate,
                        'duplicate' => true,
                        'idempotency_conflict' => false,
                        'asset_missing' => false,
                        'quota_exceeded' => false,
                        'settings_changed' => false,
                    ];
                }

                $usedBytes = $library === 'site'
                    ? (int) DB::table('site_media_assets')->where('tenant_id', $tenantId)->sum('byte_size')
                    : (int) DB::table('user_media_assets')
                        ->where('tenant_id', $tenantId)
                        ->where('owner_user_id', $userId)
                        ->sum('byte_size');

                if ($usedBytes + strlen($finalContents) > (int) $lockedSettings->storage_quota_bytes) {

                    return [
                        'asset' => null,
                        'duplicate' => false,
                        'idempotency_conflict' => false,
                        'asset_missing' => false,
                        'quota_exceeded' => true,
                        'settings_changed' => false,
                    ];
                }

                // Track the destination before writing: a failed write may still leave partial bytes.
                $storedPaths[] = $storagePath;

                if (! Storage::disk('media_private')->put($storagePath, $finalContents)
                    || ! $this->verifyStoredFile($storagePath, $finalChecksum, strlen($finalContents))) {

                    throw new \RuntimeException('Canonical media output could not be stored and verified.');
                }

                $attributes = [
                    'tenant_id' => $tenantId,
                    'folder_id' => $folderId,
                    'original_name' => mb_substr(basename((string) $file->getClientOriginalName()), 0, 255),
                    'mime_type' => $outputMime,
                    'extension' => $outputExtension,
                    'byte_size' => strlen($finalContents),
                    'source_byte_size' => strlen($sourceContents),
                    'checksum_sha256' => $finalChecksum,
                    'source_checksum_sha256' => $sourceChecksum,
                    'width' => $width,
                    'height' => $height,
                    'storage_disk' => 'media_private',
                    'original_path' => $storagePath,
                    'processing_status' => 'ready',
                    'upload_key' => null,
                    'metadata' => [
                        'alt' => trim((string) ($validated['alt'] ?? '')),
                        'is_avatar' => $isAvatar,
                        'context_type' => $validated['context_type'] ?? null,
                        'context_id' => $validated['context_id'] ?? null,
                        'source_mime_type' => $sourceMime,
                        'is_animated' => $isAnimatedGif,
                        'source_extension' => $sourceExtension,
                        'source_checksum_sha256' => $sourceChecksum,
                        'source_byte_size' => strlen($sourceContents),
                        'storage_strategy' => 'canonical_output',
                        'image_ppi' => $imagePpi,
                        'webp_quality' => $isImage && $processedContents !== null ? (int) $settings->webp_quality : null,
                    ],
                ];

                if ($library === 'site') {
                    $attributes['uploaded_by_user_id'] = $userId;
                    $asset = SiteMediaAsset::query()->create($attributes);
                } else {
                    $attributes['owner_user_id'] = $userId;
                    $asset = UserMediaAsset::query()->create($attributes);
                }

                $derivativesEnabled = ($mediaPolicy['processing']['enabled'] ?? true) === true
                    && ($mediaPolicy['processing']['derivatives']['enabled'] ?? true) === true;
                if ($isImage && $derivativesEnabled && ! $isAnimatedGif) {
                    $derivativePathOffset = count($storedPaths);
                    try {
                        app(GenerateMediaDerivatives::class)->execute(
                            $library,
                            $tenantId,
                            $userId,
                            (int) $asset->id,
                            $storagePath,
                            $finalContents,
                            (int) $settings->webp_quality,
                            $storedPaths,
                            $mediaPolicy['processing']['derivatives']['variants'] ?? ($policyRow === null ? self::DEFAULT_DERIVATIVE_VARIANTS : null),
                        );
                    } catch (Throwable $exception) {
                        $failureAction = ($mediaPolicy['error_handling']['enabled'] ?? true)
                            ? ($mediaPolicy['error_handling']['failure_action'] ?? 'reject_upload')
                            : 'reject_upload';
                        $partialDerivativePaths = array_slice($storedPaths, $derivativePathOffset);
                        if ($partialDerivativePaths !== []) {
                            $derivativeTable = $library === 'site' ? 'site_media_derivatives' : 'user_media_derivatives';
                            DB::table($derivativeTable)
                                ->where('tenant_id', $tenantId)
                                ->where('asset_id', (int) $asset->id)
                                ->whereIn('storage_path', $partialDerivativePaths)
                                ->delete();
                            foreach ($partialDerivativePaths as $partialPath) {
                                Storage::disk('media_private')->delete($partialPath);
                            }
                        }
                        $storedPaths = array_slice($storedPaths, 0, $derivativePathOffset);
                        if ($failureAction !== 'keep_original') {
                            throw $exception;
                        }
                        Log::warning('Media derivative generation failed; canonical source was preserved.', [
                            'request_id' => $request->attributes->get('request_id'),
                            'asset_id' => $asset->id,
                            'exception' => $exception::class,
                        ]);
                    }
                }

                if ($requestKey !== '') {
                    DB::table('media_upload_idempotencies')->insert([
                        'tenant_id' => $tenantId,
                        'library' => $library,
                        'owner_scope' => $ownerScope,
                        'idempotency_key' => $requestKey,
                        'source_checksum_sha256' => $sourceChecksum,
                        'asset_id' => $asset->id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                $audit = [
                    'source_mime_type' => $sourceMime,
                    'mime_type' => $outputMime,
                    'source_byte_size' => strlen($sourceContents),
                    'stored_byte_size' => strlen($finalContents),
                ];
                $this->recordAudit($library, $tenantId, $userId, (int) $asset->id, $folderId, 'asset.uploaded', $request, $audit);

                return [
                    'asset' => $asset->fresh() ?? $asset,
                    'duplicate' => false,
                    'idempotency_conflict' => false,
                    'asset_missing' => false,
                    'quota_exceeded' => false,
                    'settings_changed' => false,
                ];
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

        if ($result['idempotency_conflict']) {

            return $this->failure('IDEMPOTENCY_KEY_REUSED', 'این کلید قبلاً برای محتوای فایل دیگری استفاده شده است.', 409);
        }

        if ($result['settings_changed']) {

            return $this->failure('MEDIA_SETTINGS_CHANGED', 'تنظیمات کتابخانه هنگام پردازش تغییر کرد؛ فایل ذخیره نشد. درخواست را دوباره ارسال کنید.', 409);
        }

        if ($result['quota_exceeded']) {

            return $this->failure('STORAGE_QUOTA_EXCEEDED', 'سهمیه فضای ذخیره‌سازی حساب کافی نیست.', 413);
        }

        if ($result['asset_missing'] || $result['asset'] === null) {

            return $this->failure('IDEMPOTENCY_ASSET_UNAVAILABLE', 'فایل مرتبط با درخواست قبلی دیگر در دسترس نیست.', 409);
        }

        return response()->json([
            'message' => 'فایل با موفقیت بارگذاری شد.',
            'duplicate' => $result['duplicate'],
            'asset' => $this->assetPayload($result['asset'], $library),
        ], $result['duplicate'] ? 200 : 201);
    }

    public function versionHistory(Request $request, string $library, int|string $assetId, CurrentAccount $accounts): JsonResponse
    {
        $assetId = (int) $assetId;
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($library);
        $asset = $this->assets($library, $tenantId, $userId)->find($assetId);

        if ($asset === null) {

            return $this->failure('ASSET_NOT_FOUND', 'فایل موردنظر پیدا نشد یا در دسترس نیست.', 404);
        }

        $table = $library === 'site' ? 'site_media_asset_versions' : 'user_media_asset_versions';
        $query = DB::table($table)
            ->where('tenant_id', $tenantId)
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
        [$tenantId, $userId] = $this->identity($request, $accounts);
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

        $asset = $this->assets($library, $tenantId, $userId)->lockForUpdate()->find($assetId);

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
                ->where('tenant_id', $tenantId)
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

        $settings = $this->getOrCreateSettings($tenantId, $library, $userId);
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

        $scanFailure = $this->scanForMalware($sourcePath, $contents, $library, $tenantId, $userId, $request);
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
                    $processingPolicy = app(MediaProcessingPolicyResolver::class)->forLibrary($tenantId, $library);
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
                $library, $tenantId, $userId, $assetId, $asset, $disk, $diskName, $finalContents, $checksum,
                $sourceChecksum, $contents, $sourceMime, $outputMime, $outputExtension, $width, $height, $isImage,
                $imagePpi, $processedContents, $settings, &$createdPaths, &$removedDerivatives, $request,
            ): array {
                $locked = $this->assets($library, $tenantId, $userId)->lockForUpdate()->find($assetId);

                if ($locked === null || $locked->original_path !== $asset->original_path) {

                    throw new \RuntimeException('Asset changed during replacement.');
                }

                if ($library === 'site' && $isImage) {
                    $usageCount = SiteMediaUsage::query()
                        ->where('tenant_id', $tenantId)
                        ->where('asset_id', $assetId)
                        ->count();

                    if ($usageCount > 1) {

                        return ['blocked_multiple_usages' => $usageCount, 'settings_changed' => false, 'quota_exceeded' => false];
                    }
                }

                $lockedSettings = DB::table($this->settingsTable($library))
                    ->where($this->settingsScope($library, $tenantId, $userId))
                    ->lockForUpdate()
                    ->first();

                if ($lockedSettings === null) {

                    throw new \RuntimeException('Media library settings could not be locked.');
                }

                if ($this->settingsPayload($settings) !== $this->settingsPayload($lockedSettings)) {

                    return ['settings_changed' => true, 'quota_exceeded' => false];
                }

                $usedBytes = $library === 'site'
                    ? (int) DB::table('site_media_assets')->where('tenant_id', $tenantId)->sum('byte_size')
                    : (int) DB::table('user_media_assets')
                        ->where('tenant_id', $tenantId)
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
                $versionQuery = DB::table($table)->where('tenant_id', $tenantId)->where('asset_id', $assetId);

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
                    'tenant_id' => $tenantId,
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
                $derivativeQuery = DB::table($derivativeTable)->where('tenant_id', $tenantId)->where('asset_id', $assetId);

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

                $this->recordAudit($library, $tenantId, $userId, $assetId, $locked->folder_id, 'asset.version_created', $request, [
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
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($library);
        $asset = $this->assets($library, $tenantId, $userId)->lockForUpdate()->find($assetId);

        if ($asset === null || $asset->processing_status !== 'ready') {

            return $this->failure('ASSET_NOT_FOUND', 'فایل موردنظر پیدا نشد یا در دسترس نیست.', 404);
        }

        $table = $library === 'site' ? 'site_media_asset_versions' : 'user_media_asset_versions';
        $versionQuery = DB::table($table)->where('tenant_id', $tenantId)->where('asset_id', $assetId)->where('id', $versionId);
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
                $library, $tenantId, $userId, $assetId, $versionId, $asset, $version, $versionContents, $disk, $diskName,
                $table, &$createdPaths, &$removedDerivatives, $request,
            ): array {
                $locked = $this->assets($library, $tenantId, $userId)->lockForUpdate()->find($assetId);

                if ($locked === null || $locked->original_path !== $asset->original_path) {

                    throw new \RuntimeException('Asset changed during version restore.');
                }
                $currentPath = (string) $locked->original_path;

                if (! $disk->exists($currentPath)) {

                    throw new \RuntimeException('Current asset file is missing.');
                }
                $currentContents = $disk->get($currentPath);
                $currentChecksum = hash('sha256', $currentContents);
                $versionQuery = DB::table($table)->where('tenant_id', $tenantId)->where('asset_id', $assetId)->where('id', $version->id);
                $versionQuery->whereNull('deleted_at');

                if ($library === 'user') {
                    $versionQuery->where('owner_user_id', $userId);
                }

                if (! $versionQuery->exists()) {

                    throw new \RuntimeException('Selected version is no longer available.');
                }
                $maxQuery = DB::table($table)->where('tenant_id', $tenantId)->where('asset_id', $assetId);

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
                    'tenant_id' => $tenantId,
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
                $derivativeQuery = DB::table($derivativeTable)->where('tenant_id', $tenantId)->where('asset_id', $assetId);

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

                $this->recordAudit($library, $tenantId, $userId, $assetId, $locked->folder_id, 'asset.version_restored', $request, [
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
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($library);
        $result = $deleteVersion->execute(
            $library,
            $tenantId,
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
        $requestedVariant = $request->validate([
            'variant' => ['sometimes', 'in:thumbnail,thumbnail_list,small,medium,large,product_main,webp'],
        ])['variant'] ?? 'webp';
        $sourceMime = (string) ($asset->metadata['source_mime_type'] ?? $asset->mime_type);

        if (str_starts_with($sourceMime, 'image/')) {
            $derivativeTable = $library === 'site' ? 'site_media_derivatives' : 'user_media_derivatives';
            $derivativeQuery = DB::table($derivativeTable)
                ->where('tenant_id', $tenantId)
                ->where('asset_id', $assetId)
                ->where('status', 'ready');

            if ($library === 'user') {
                $derivativeQuery->where('owner_user_id', $userId);
            }
            $derivative = (clone $derivativeQuery)
                ->where('variant', $requestedVariant)
                ->orderByDesc('created_at')
                ->first();

            // Small source images may not need a thumbnail derivative. Fall back to canonical WebP.
            if ($derivative === null && $requestedVariant !== 'webp') {
                $derivative = (clone $derivativeQuery)
                    ->where('variant', 'webp')
                    ->orderByDesc('created_at')
                    ->first();
            }

            if ($derivative === null) {
                $isCanonicalOutput = ($asset->metadata['storage_strategy'] ?? null) === 'canonical_output';

                if (! $isCanonicalOutput && $sourceMime !== 'image/webp') {

                    return $this->failure('ASSET_DERIVATIVE_MISSING', 'نسخه WebP تصویر در دسترس نیست.', 409);
                }
                $downloadMime = (string) $asset->mime_type;
                $downloadName = pathinfo((string) $asset->original_name, PATHINFO_FILENAME).'.'.(string) $asset->extension;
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

        $this->recordAudit($library, $tenantId, $userId, $assetId, null, $requestedVariant === 'webp' ? 'asset.downloaded' : 'asset.previewed', $request, [
            'delivery_mime_type' => $downloadMime,
            'requested_variant' => $requestedVariant,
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
            [
                'Content-Type' => $downloadMime,
                'X-Content-Type-Options' => 'nosniff',
                'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            ],
        );
    }

    public function publicDownload(Request $request, int|string $assetId): StreamedResponse|JsonResponse|Response
    {
        $hostHeader = trim((string) $request->header('X-Site-Domain', ''));
        $host = strtolower(rtrim(preg_replace('/:\\d+$/', '', $hostHeader) ?? $hostHeader, '.'));

        if (
            $host === ''
            || strlen($host) > 253
            || ! preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D', $host)
            || str_contains($host, '..')
        ) {
            return $this->failure('PUBLIC_SITE_NOT_FOUND', 'وب‌سایت عمومی پیدا نشد.', 404);
        }

        $site = DB::table('tenant_site_domains')
            ->whereRaw('LOWER(hostname) = ?', [$host])
            ->where('is_primary', true)
            ->first();

        if ($site === null) {
            return $this->failure('PUBLIC_SITE_NOT_FOUND', 'وب‌سایت عمومی پیدا نشد.', 404);
        }

        $asset = SiteMediaAsset::query()
            ->where('tenant_id', (string) $site->tenant_id)
            ->where('processing_status', 'ready')
            ->find((int) $assetId);

        if ($asset === null || ! str_starts_with((string) $asset->mime_type, 'image/')) {
            return $this->failure('PUBLIC_MEDIA_NOT_FOUND', 'تصویر عمومی پیدا نشد.', 404);
        }

        $publishedPageIds = DB::table('site_media_usages')
            ->where('tenant_id', (string) $site->tenant_id)
            ->where('asset_id', (int) $asset->id)
            ->where('content_type', 'content_page')
            ->pluck('content_id')
            ->filter(static fn (mixed $contentId): bool => ctype_digit((string) $contentId))
            ->map(static fn (mixed $contentId): int => (int) $contentId)
            ->all();

        $isPublishedUsage = $publishedPageIds !== [] && DB::table('content_pages')
            ->where('tenant_id', (string) $site->tenant_id)
            ->where('status', 'published')
            ->whereIn('id', $publishedPageIds)
            ->exists();

        if (! $isPublishedUsage) {
            return $this->failure('PUBLIC_MEDIA_NOT_FOUND', 'تصویر عمومی پیدا نشد.', 404);
        }

        $validated = $request->validate([
            'variant' => ['sometimes', 'in:thumbnail,thumbnail_list,small,medium,full,webp'],
        ]);
        $variant = (string) ($validated['variant'] ?? 'medium');
        $derivative = DB::table('site_media_derivatives')
            ->where('tenant_id', (string) $site->tenant_id)
            ->where('asset_id', (int) $asset->id)
            ->where('status', 'ready')
            ->where('variant', $variant)
            ->orderByDesc('created_at')
            ->first();

        if ($derivative === null && $variant !== 'webp') {
            $derivative = DB::table('site_media_derivatives')
                ->where('tenant_id', (string) $site->tenant_id)
                ->where('asset_id', (int) $asset->id)
                ->where('status', 'ready')
                ->where('variant', 'webp')
                ->orderByDesc('created_at')
                ->first();
        }

        $downloadPath = (string) $asset->original_path;
        $downloadMime = (string) $asset->mime_type;
        $checksum = (string) $asset->checksum_sha256;

        if ($derivative !== null) {
            $downloadPath = (string) $derivative->storage_path;
            $downloadMime = (string) $derivative->mime_type;
            $checksum = (string) $derivative->checksum_sha256;
        } else {
            $sourceMime = (string) ($asset->metadata['source_mime_type'] ?? $asset->mime_type);
            $isCanonicalOutput = ($asset->metadata['storage_strategy'] ?? null) === 'canonical_output';

            if (! $isCanonicalOutput && $sourceMime !== 'image/webp') {
                return $this->failure('PUBLIC_MEDIA_VARIANT_UNAVAILABLE', 'نسخه بهینه تصویر در دسترس نیست.', 404);
            }
        }

        $disk = Storage::disk('media_private');

        if (! $disk->exists($downloadPath)) {
            return $this->failure('PUBLIC_MEDIA_NOT_FOUND', 'فایل تصویر در دسترس نیست.', 404);
        }

        $etag = '"'.hash('sha256', $checksum).'"';
        $headers = [
            'Content-Type' => $downloadMime,
            'Content-Length' => (string) $disk->size($downloadPath),
            'ETag' => $etag,
            'Cache-Control' => 'public, max-age=300, stale-while-revalidate=600',
            'Vary' => 'X-Site-Domain',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
            'Cross-Origin-Resource-Policy' => 'same-site',
        ];

        if (trim((string) $request->header('If-None-Match')) === $etag) {
            return response('', 304, $headers);
        }

        return response()->stream(
            static function () use ($disk, $downloadPath): void {
                $stream = $disk->readStream($downloadPath);

                if (is_resource($stream)) {
                    fpassthru($stream);
                    fclose($stream);
                }
            },
            200,
            $headers,
        );
    }

    public function siteMediaOwners(Request $request, string $library, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId] = $this->identity($request, $accounts);
        abort_unless($this->library($library) === 'site', 404);

        return $this->mediaOwners($request, $tenantId, 'site');
    }

    public function adminUserMediaOwners(Request $request, string $library, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId] = $this->identity($request, $accounts);
        abort_unless($this->library($library) === 'user', 404);

        return $this->mediaOwners($request, $tenantId, 'user');
    }

    private function mediaOwners(Request $request, string $tenantId, string $library): JsonResponse
    {
        $filters = $request->validate(['q' => ['sometimes', 'string', 'min:1', 'max:160']]);
        $ownersQuery = $library === 'site'
            ? DB::table('site_media_assets as a')
                ->leftJoin('media_asset_transfer_lineages as l', static function ($join): void {
                    $join->on('l.destination_asset_id', '=', 'a.id')
                        ->where('l.destination_library', '=', 'site');
                })
                ->where('a.tenant_id', $tenantId)
                ->where('a.processing_status', '<>', 'transfer_pending')
                ->whereNull('a.deleted_at')
                ->selectRaw('COALESCE(l.original_owner_user_id, a.uploaded_by_user_id)')
            : DB::table('user_media_assets as a')
                ->where('a.tenant_id', $tenantId)
                ->where('a.processing_status', '<>', 'transfer_pending')
                ->whereNull('a.deleted_at')
                ->select('a.owner_user_id');

        $owners = DB::table('users as u')
            ->join('identity_memberships as m', 'm.user_id', '=', 'u.id')
            ->where('m.tenant_id', $tenantId)
            ->whereIn('u.id', $ownersQuery)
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

    public function adminUserMediaIndex(Request $request, string $library, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId, $userId] = $this->identity($request, $accounts);
        abort_unless($this->library($library) === 'user', 404);

        $filters = $request->validate([
            'q' => ['sometimes', 'string', 'max:160'],
            'owner' => ['sometimes', 'in:all,mine'],
            'owner_user_id' => ['sometimes', 'integer', 'min:1'],
            'type' => ['sometimes', 'in:image,video,audio,document,font,other'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'status' => ['sometimes', 'string', 'max:40'],
            'min_size' => ['sometimes', 'integer', 'min:0'],
            'max_size' => ['sometimes', 'integer', 'min:0', 'gte:min_size'],
            'sort' => ['sometimes', 'in:created_at,name,size'],
            'direction' => ['sometimes', 'in:asc,desc'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'with_deleted' => ['sometimes', 'boolean'],
        ]);

        $query = UserMediaAsset::query()
            ->where('tenant_id', $tenantId)
            ->where('processing_status', '<>', 'transfer_pending');

        if (($filters['with_deleted'] ?? false) === true) {
            $query->withTrashed();
        }

        $ownerId = ($filters['owner'] ?? null) === 'mine'
            ? $userId
            : (isset($filters['owner_user_id']) ? (int) $filters['owner_user_id'] : null);
        if ($ownerId !== null) {
            $query->where('owner_user_id', $ownerId);
        }

        if (isset($filters['status'])) {
            $query->where('processing_status', $filters['status']);
        }

        if (isset($filters['min_size'])) {
            $query->where('byte_size', '>=', (int) $filters['min_size']);
        }

        if (isset($filters['max_size'])) {
            $query->where('byte_size', '<=', (int) $filters['max_size']);
        }

        if (isset($filters['q']) && trim($filters['q']) !== '') {
            $query->where('original_name', 'like', '%'.addcslashes(trim($filters['q']), '%_\\\\').'%');
        }

        if (isset($filters['from'])) {
            $query->whereDate('created_at', '>=', $filters['from']);
        }

        if (isset($filters['to'])) {
            $query->whereDate('created_at', '<=', $filters['to']);
        }

        if (isset($filters['type'])) {
            $pattern = match ($filters['type']) {
                'image' => 'image/%',
                'video' => 'video/%',
                'audio' => 'audio/%',
                'font' => null,
                'document' => null,
                default => null,
            };

            if ($pattern !== null) {
                $query->where('mime_type', 'like', $pattern);
            } elseif ($filters['type'] === 'font') {
                $query->where(static function (EloquentBuilder $builder): void {
                    $builder->where('mime_type', 'like', 'font/%')
                        ->orWhere('mime_type', 'like', 'application/x-font-%');
                });
            } elseif ($filters['type'] === 'document') {
                $query->whereIn('mime_type', [
                    'application/pdf', 'text/plain', 'text/csv', 'application/msword',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'application/vnd.ms-powerpoint',
                    'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                ]);
            } else {
                $query->whereNot(function (EloquentBuilder $builder): void {

                    foreach (['image/%', 'video/%', 'audio/%', 'font/%'] as $mime) {
                        $builder->orWhere('mime_type', 'like', $mime);
                    }
                    $builder->orWhereIn('mime_type', [
                        'application/pdf', 'text/plain', 'text/csv', 'application/msword',
                        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                        'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'application/vnd.ms-powerpoint',
                        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                    ]);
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
            ->paginate((int) ($filters['per_page'] ?? 30));
        $ownership = $this->assetOwnershipMetadata($assets->getCollection()->all(), 'user');
        $assets->setCollection($assets->getCollection()->map(
            fn (UserMediaAsset $asset): array => [
                ...$this->assetPayload($asset, 'user', $ownership[(int) $asset->id] ?? []),
                'original_name' => $asset->original_name,
                'owner_user_id' => (int) $asset->getAttribute('owner_user_id'),
            ],
        ));

        return response()->json(['message' => 'فهرست مرکزی فایل‌های کاربران دریافت شد.', 'assets' => $assets]);
    }

    public function adminUserMediaShow(
        Request $request,
        string $library,
        int|string $assetId,
        CurrentAccount $accounts,
    ): JsonResponse {
        [$tenantId] = $this->identity($request, $accounts);
        abort_unless($this->library($library) === 'user', 404);

        $asset = UserMediaAsset::query()
            ->where('tenant_id', $tenantId)
            ->where('processing_status', '<>', 'transfer_pending')
            ->withTrashed()
            ->find((int) $assetId);

        if ($asset === null) {

            return $this->failure('ASSET_NOT_FOUND', 'فایل موردنظر پیدا نشد یا در دسترس نیست.', 404);
        }

        $versions = DB::table('user_media_asset_versions')
            ->where('tenant_id', $tenantId)
            ->where('owner_user_id', $asset->owner_user_id)
            ->where('asset_id', $asset->id)
            ->orderByDesc('version_number')
            ->get(['id', 'version_number', 'checksum_sha256', 'byte_size', 'created_at', 'deleted_at']);

        $derivatives = DB::table('user_media_derivatives')
            ->where('tenant_id', $tenantId)
            ->where('owner_user_id', $asset->owner_user_id)
            ->where('asset_id', $asset->id)
            ->orderBy('variant')
            ->get(['id', 'version_id', 'variant', 'mime_type', 'width', 'height', 'status', 'created_at']);

        $watermarkReferences = DB::table('user_media_watermark_presets')
            ->where('tenant_id', $tenantId)
            ->where('owner_user_id', $asset->owner_user_id)
            ->where('logo_asset_id', $asset->id)
            ->get(['id', 'name', 'kind', 'is_default']);

        $auditEvents = DB::table('user_media_audit_events')
            ->where('tenant_id', $tenantId)
            ->where('owner_user_id', $asset->owner_user_id)
            ->where('asset_id', $asset->id)
            ->orderByDesc('created_at')
            ->limit(100)
            ->get(['id', 'actor_user_id', 'owner_user_id', 'action', 'request_id', 'metadata', 'created_at']);

        return response()->json([
            'asset' => [
                ...$this->assetPayload($asset, 'user'),
                'original_name' => $asset->original_name,
                'owner_user_id' => (int) $asset->getAttribute('owner_user_id'),
            ],
            'versions' => $versions,
            'derivatives' => $derivatives,
            'known_references' => [
                'watermark_presets' => $watermarkReferences,
                'total' => $watermarkReferences->count(),
            ],
            'audit_events' => $auditEvents,
        ]);
    }

    public function transferToUser(
        Request $request,
        string $library,
        int|string $assetId,
        CurrentAccount $accounts,
        AuthorizationService $authorization,
        TransferSiteMediaAssetToUser $transfer,
    ): JsonResponse {
        [$tenantId, $userId] = $this->identity($request, $accounts);
        abort_unless($this->library($library) === 'site', 404);
        $authorizationContext = $request->attributes->get('authorization_context', []);

        if (! is_array($authorizationContext)
            || ! $authorization->allowsForContext($tenantId, $userId, 'user_media.assets.manage', $authorizationContext)) {

            return $this->failure('MEDIA_PERMISSION_DENIED', 'برای کتابخانه مقصد مجوز مدیریت رسانه ندارید.', 403);
        }

        $data = $request->validate([
            'operation' => ['required', 'in:copy,move'],
            'folder_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        if (($data['folder_id'] ?? null) !== null) {

            return $this->failure('USER_MEDIA_FOLDERS_DISABLED', 'کتابخانه شخصی پوشه‌بندی ندارد.', 422);
        }

        $source = SiteMediaAsset::query()->where('tenant_id', $tenantId)->find((int) $assetId);

        if ($source === null) {

            return $this->failure('ASSET_NOT_FOUND', 'فایل موردنظر پیدا نشد.', 404);
        }

        // A persisted User -> Site lineage is the only authority for restoration ownership.
        $sourceLineage = DB::table('media_asset_transfer_lineages')
            ->where('tenant_id', $tenantId)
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
            $canRestoreOriginal = $authorization->allowsForContext(
                $tenantId,
                $userId,
                'user_media.assets.restore_original_owner',
                $authorizationContext,
            );

            if ($destinationOwnerId !== $userId) {
                $canRestoreOriginal = $canRestoreOriginal && $authorization->allowsForContext(
                    $tenantId,
                    $userId,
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

            if (! $authorization->allowsForContext(
                $tenantId,
                $userId,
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
                $tenantId,
                $userId,
                $destinationOwnerId,
                (int) $assetId,
                null,
                (string) $data['operation'],
                $request->attributes->get('request_id'),
            );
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
        [$tenantId, $userId] = $this->identity($request, $accounts);
        abort_unless($this->library($library) === 'user', 404);
        $authorizationContext = $request->attributes->get('authorization_context', []);

        if (! is_array($authorizationContext)
            || ! $authorization->allowsForContext($tenantId, $userId, 'site_media.assets.manage', $authorizationContext)) {

            return $this->failure('MEDIA_PERMISSION_DENIED', 'برای کتابخانه مقصد مجوز مدیریت رسانه ندارید.', 403);
        }

        $data = $request->validate([
            'operation' => ['required', 'in:copy,move'],
            'folder_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'source_owner_user_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $source = UserMediaAsset::query()->where('tenant_id', $tenantId)->find((int) $assetId);

        if ($source === null) {

            return $this->failure('ASSET_NOT_FOUND', 'فایل موردنظر پیدا نشد.', 404);
        }
        $sourceOwnerId = (int) $source->owner_user_id;

        if (isset($data['source_owner_user_id']) && (int) $data['source_owner_user_id'] !== $sourceOwnerId) {

            return $this->failure('SOURCE_OWNER_MISMATCH', 'مالک فایل با مالک اعلام‌شده مطابقت ندارد.', 422);
        }

        if ($sourceOwnerId !== $userId
            && ! $authorization->allowsForContext($tenantId, $userId, 'user_media.assets.view_all', $authorizationContext)) {

            return $this->failure('MEDIA_PERMISSION_DENIED', 'برای مشاهده گالری این کاربر مجوز ندارید.', 403);
        }

        try {
            $result = $transfer->execute(
                $tenantId,
                $userId,
                $sourceOwnerId,
                (int) $assetId,
                isset($data['folder_id']) ? (int) $data['folder_id'] : null,
                (string) $data['operation'],
                $request->attributes->get('request_id'),
            );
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
        [$tenantId, $userId] = $this->identity($request, $accounts);
        abort_unless($this->library($library) === 'user', 404);

        $authorizationContext = $request->attributes->get('authorization_context', []);

        if (! is_array($authorizationContext)
            || ! $authorization->allowsForContext($tenantId, $userId, 'site_media.assets.manage', $authorizationContext)) {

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

        if ($folderId !== null && ! $this->folder('site', $tenantId, $userId, $folderId)) {

            return $this->failure('FOLDER_NOT_FOUND', 'پوشه مقصد پیدا نشد.', 404);
        }

        $results = [];
        $reportableByOwner = [];

        foreach ($data['asset_ids'] as $rawId) {
            $assetId = (int) $rawId;
            $source = UserMediaAsset::query()->where('tenant_id', $tenantId)->find($assetId);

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

            if (! DB::table('identity_memberships')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $sourceOwnerId)
                ->where('status', 'active')
                ->exists()) {
                $item = [
                    'asset_id' => $assetId,
                    'source_owner_user_id' => null,
                    'status' => 'failed',
                    'operation' => (string) $data['operation'],
                    'code' => 'OWNER_NOT_IN_TENANT',
                ];
                $results[] = $item;

                continue;
            }

            if ($sourceOwnerId !== $userId
                && ! $authorization->allowsForContext($tenantId, $userId, 'user_media.assets.view_all', $authorizationContext)) {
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
                    $tenantId,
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
            $this->recordUserMediaBulkReport($tenantId, (int) $ownerId, $userId, 'transfer_to_site_'.$data['operation'], $ownerResults, [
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
        [$tenantId, $userId] = $this->identity($request, $accounts);
        abort_unless($this->library($library) === 'site', 404);

        $authorizationContext = $request->attributes->get('authorization_context', []);

        if (! is_array($authorizationContext)
            || ! $authorization->allowsForContext($tenantId, $userId, 'user_media.assets.manage', $authorizationContext)) {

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
            $source = SiteMediaAsset::query()->where('tenant_id', $tenantId)->find($assetId);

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
                ->where('tenant_id', $tenantId)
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
                $canRestoreOriginal = $authorization->allowsForContext(
                    $tenantId,
                    $userId,
                    'user_media.assets.restore_original_owner',
                    $authorizationContext,
                );

                if ($destinationOwnerId !== $userId) {
                    $canRestoreOriginal = $canRestoreOriginal && $authorization->allowsForContext(
                        $tenantId,
                        $userId,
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
                    || ! $authorization->allowsForContext(
                        $tenantId,
                        $userId,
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
                    $tenantId,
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
            $this->recordUserMediaBulkReport($tenantId, (int) $ownerId, $userId, 'transfer_from_site_'.$data['operation'], $ownerResults, [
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

        if ($library === 'user' && ($validated['folder_id'] ?? null) !== null) {

            return $this->failure('USER_MEDIA_FOLDERS_DISABLED', 'کتابخانه شخصی پوشه‌بندی ندارد.', 422);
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

    public function bulkPurge(
        Request $request,
        string $library,
        CurrentAccount $accounts,
        AuthorizationService $authorization,
    ): JsonResponse {
        [$tenantId, $userId] = $this->identity($request, $accounts);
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
                $result = DB::transaction(function () use ($library, $tenantId, $userId, $assetId, $request, $authorization, $authorizationContext): array {

                    if ($library === 'user') {
                        $asset = UserMediaAsset::query()
                            ->where('tenant_id', $tenantId)
                            ->withTrashed()
                            ->lockForUpdate()
                            ->find($assetId);

                        if ($asset === null) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => null, 'status' => 'failed', 'code' => 'ASSET_NOT_FOUND'];
                        }
                        $ownerId = (int) $asset->getAttribute('owner_user_id');

                        if (! DB::table('identity_memberships')->where('tenant_id', $tenantId)->where('user_id', $ownerId)->where('status', 'active')->exists()) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => null, 'status' => 'failed', 'code' => 'OWNER_NOT_IN_TENANT'];
                        }

                        if ($ownerId !== $userId
                            && (! is_array($authorizationContext)
                                || ! $authorization->allowsForContext($tenantId, $userId, 'user_media.assets.view_all', $authorizationContext))) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => null, 'status' => 'failed', 'code' => 'MEDIA_PERMISSION_DENIED'];
                        }
                        DB::table('users')->where('id', $ownerId)->lockForUpdate()->first();
                    } else {
                        $ownerId = $userId;
                        $asset = SiteMediaAsset::query()
                            ->where('tenant_id', $tenantId)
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
                            || DB::table('user_media_watermark_presets')->where('tenant_id', $tenantId)->where('owner_user_id', $ownerId)->where('logo_asset_id', $assetId)->lockForUpdate()->exists()
                        : SiteMediaUsage::query()->where('tenant_id', $tenantId)->where('asset_id', $assetId)->lockForUpdate()->exists()
                            || DB::table('site_media_watermark_presets')->where('tenant_id', $tenantId)->where('logo_asset_id', $assetId)->lockForUpdate()->exists();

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
                            'tenant_id' => $tenantId,
                            'actor_user_id' => $userId,
                            'owner_user_id' => $ownerId,
                            'asset_id' => $assetId,
                            'action' => 'asset.purge_requested',
                            'request_id' => $request->attributes->get('request_id'),
                            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                            'created_at' => now(),
                        ]);
                    } else {
                        $this->recordAudit('site', $tenantId, $userId, $assetId, null, 'asset.purge_requested', $request, $metadata);
                    }

                    DB::afterCommit(static function () use ($library, $tenantId, $ownerId, $assetId, $request, $userId): void {
                        PurgeMediaAsset::dispatch(
                            $library,
                            $tenantId,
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
            $this->recordUserMediaBulkReport($tenantId, (int) $ownerId, $userId, 'hard_delete', $ownerResults, [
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

    /**
     * @param array<int, array<string, mixed>> $results
     * @param array<string, int> $summary
     */
    private function recordUserMediaBulkReport(
        string $tenantId,
        int $ownerId,
        int $actorId,
        string $operation,
        array $results,
        array $summary,
        Request $request,
    ): void {
        DB::transaction(function () use ($tenantId, $ownerId, $actorId, $operation, $results, $summary, $request): void {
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
                'tenant_id' => $tenantId,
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
            ), $tenantId);
        });
    }

    private function bulkOperation(
        Request $request,
        string $library,
        CurrentAccount $accounts,
        AuthorizationService $authorization,
        string $operation,
    ): JsonResponse {
        [$tenantId, $userId] = $this->identity($request, $accounts);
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

        if ($operation === 'move' && $folderId !== null && ! $this->folder('site', $tenantId, $userId, (int) $folderId)) {

            return $this->failure('FOLDER_NOT_FOUND', 'پوشه مقصد پیدا نشد.', 404);
        }

        $authorizationContext = $request->attributes->get('authorization_context', []);
        $results = [];

        foreach ($data['asset_ids'] as $rawId) {
            $assetId = (int) $rawId;

            try {
                $result = DB::transaction(function () use (
                    $library,
                    $tenantId,
                    $userId,
                    $assetId,
                    $operation,
                    $folderId,
                    $request,
                    $authorization,
                    $authorizationContext,
                ): array {

                    if ($library === 'user') {
                        $query = UserMediaAsset::query()->where('tenant_id', $tenantId);

                        if (in_array($operation, ['delete', 'restore'], true)) {
                            $query->withTrashed();
                        }
                        $asset = $query->lockForUpdate()->find($assetId);

                        if ($asset === null) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => null, 'status' => 'failed', 'code' => 'ASSET_NOT_FOUND'];
                        }

                        $ownerId = (int) $asset->getAttribute('owner_user_id');

                        if ($ownerId !== $userId
                            && (! is_array($authorizationContext)
                                || ! $authorization->allowsForContext($tenantId, $userId, 'user_media.assets.view_all', $authorizationContext))) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => null, 'status' => 'failed', 'code' => 'MEDIA_PERMISSION_DENIED'];
                        }

                        if (! DB::table('identity_memberships')->where('tenant_id', $tenantId)->where('user_id', $ownerId)->where('status', 'active')->exists()) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => null, 'status' => 'failed', 'code' => 'OWNER_NOT_IN_TENANT'];
                        }
                        DB::table('users')->where('id', $ownerId)->lockForUpdate()->first();
                    } else {
                        $ownerId = $userId;
                        $query = SiteMediaAsset::query()->where('tenant_id', $tenantId);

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
                            ? DB::table('user_media_watermark_presets')->where('tenant_id', $tenantId)->where('owner_user_id', $ownerId)->where('logo_asset_id', $assetId)->lockForUpdate()->exists()
                            : SiteMediaUsage::query()->where('tenant_id', $tenantId)->where('asset_id', $assetId)->lockForUpdate()->exists()
                                || DB::table('site_media_watermark_presets')->where('tenant_id', $tenantId)->where('logo_asset_id', $assetId)->lockForUpdate()->exists();

                        if ($avatarInUse || $otherReferences) {

                            return [
                                'asset_id' => $assetId,
                                'source_owner_user_id' => $ownerResultId,
                                'status' => 'failed',
                                'code' => $avatarInUse ? 'AVATAR_IN_USE' : 'ASSET_IN_USE',
                            ];
                        }

                        $asset->delete();
                        $settings = $this->getOrCreateSettings($tenantId, $library, $ownerId);
                        $retentionDays = max(1, (int) ($settings->trash_retention_days ?? 30));
                        $purgeAt = $asset->deleted_at?->copy()->addDays($retentionDays) ?? now()->addDays($retentionDays);
                        DB::afterCommit(static function () use ($library, $tenantId, $ownerId, $assetId, $request, $userId, $purgeAt): void {
                            PurgeMediaAsset::dispatch(
                                $library,
                                $tenantId,
                                $ownerId,
                                $assetId,
                                $request->attributes->get('request_id'),
                                $userId,
                            )->delay($purgeAt);
                        });

                        $this->recordAudit($library, $tenantId, $userId, $assetId, null, 'asset.deleted', $request, [
                            'source' => 'bulk',
                            'retention_days' => $retentionDays,
                            'purge_scheduled_at' => $purgeAt->toISOString(),
                        ], $library === 'user' ? $ownerId : null);
                    } elseif ($operation === 'restore') {
                        if (! $asset->trashed()) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => $ownerResultId, 'status' => 'skipped', 'code' => 'ASSET_NOT_DELETED'];
                        }

                        $restoreError = $this->restorableAssetError($library, $tenantId, $ownerId, $asset);

                        if ($restoreError !== null) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => $ownerResultId, 'status' => 'failed', 'code' => $restoreError];
                        }

                        if (! $asset->restore()) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => $ownerResultId, 'status' => 'failed', 'code' => 'ASSET_RESTORE_FAILED'];
                        }

                        $this->recordAudit($library, $tenantId, $userId, $assetId, null, 'asset.restored', $request, ['source' => 'bulk'], $library === 'user' ? $ownerId : null);
                    } else {
                        if ($asset->trashed()) {

                            return ['asset_id' => $assetId, 'source_owner_user_id' => null, 'status' => 'failed', 'code' => 'ASSET_NOT_ACTIVE'];
                        }
                        $asset->folder_id = $folderId;
                        $asset->save();
                        $this->recordAudit('site', $tenantId, $userId, $assetId, $folderId === null ? null : (int) $folderId, 'asset.moved', $request, [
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

                if (is_int($ownerId) && ! in_array($item['code'] ?? null, ['MEDIA_PERMISSION_DENIED', 'OWNER_NOT_IN_TENANT'], true)) {
                    $reportableByOwner[$ownerId][] = $item;
                }
            }

            foreach ($reportableByOwner as $ownerId => $ownerResults) {
                $succeeded = count(array_filter($ownerResults, static fn (array $item): bool => $item['status'] === 'success'));
                $failed = count(array_filter($ownerResults, static fn (array $item): bool => $item['status'] === 'failed'));
                $this->recordUserMediaBulkReport($tenantId, (int) $ownerId, $userId, $operation, $ownerResults, [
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

    public function destroy(Request $request, string $library, int|string $assetId, CurrentAccount $accounts): JsonResponse
    {
        $assetId = (int) $assetId;
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($library);

        if ($library === 'user') {
            $result = DB::transaction(function () use ($tenantId, $userId, $assetId, $request): ?string {
                DB::table('users')->where('id', $userId)->lockForUpdate()->first();
                $asset = $this->assets('user', $tenantId, $userId)->lockForUpdate()->find($assetId);

                if ($asset === null) {

                    return 'ASSET_NOT_FOUND';
                }

                if (($asset->metadata['is_system'] ?? false) === true) {

                    return 'ASSET_SYSTEM_PROTECTED';
                }

                if (DB::table('users')->where('id', $userId)->where('avatar_asset_id', $assetId)->exists()) {

                    return 'AVATAR_IN_USE';
                }

                $asset->delete();
                $this->recordAudit('user', $tenantId, $userId, $assetId, null, 'asset.deleted', $request);

                return null;
            });

            if ($result === 'ASSET_NOT_FOUND') {

                return $this->failure('ASSET_NOT_FOUND', 'فایل موردنظر پیدا نشد یا قبلاً حذف شده است.', 404);
            }

            if ($result === 'ASSET_SYSTEM_PROTECTED') {

                return $this->failure('ASSET_SYSTEM_PROTECTED', 'امکان حذف این فایل وجود ندارد؛ فایل موردنیاز سیستم است.', 409);
            }

            if ($result === 'AVATAR_IN_USE') {

                return $this->failure('AVATAR_IN_USE', 'ابتدا این تصویر را از پروفایل خود بردارید؛ سپس می‌توانید آن را حذف کنید.', 409);
            }

            return response()->json(['message' => 'فایل با موفقیت حذف شد.']);
        }

        $asset = $this->assets($library, $tenantId, $userId)->find($assetId);

        if ($asset === null) {

            return $this->failure('ASSET_NOT_FOUND', 'فایل موردنظر پیدا نشد یا قبلاً حذف شده است.', 404);
        }

        if (($asset->metadata['is_system'] ?? false) === true) {

            return $this->failure('ASSET_SYSTEM_PROTECTED', 'امکان حذف این فایل وجود ندارد؛ فایل موردنیاز سیستم است.', 409);
        }

        if (SiteMediaUsage::query()->where('tenant_id', $tenantId)->where('asset_id', $assetId)->exists()) {
            $history = app(MediaUsageAltService::class)->history($tenantId, $assetId);

            return $this->failure(
                'ASSET_IN_USE',
                'امکان حذف وجود ندارد؛ این فایل در محتوای دیگری استفاده شده است.',
                409,
                [
                    'usage_count' => count($history['usages']),
                    'usages' => $history['usages'],
                ],
            );
        }
        $asset->delete();
        $this->recordAudit($library, $tenantId, $userId, $assetId, null, 'asset.deleted', $request);

        return response()->json(['message' => 'فایل با موفقیت حذف شد.']);
    }

    public function purge(Request $request, string $library, int|string $assetId, CurrentAccount $accounts): JsonResponse
    {
        $assetId = (int) $assetId;
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($library);
        $asset = $this->assets($library, $tenantId, $userId)->withTrashed()->find($assetId);

        if ($asset === null || ! $asset->trashed()) {

            return $this->failure('ASSET_NOT_FOUND', 'فایل حذف‌شده پیدا نشد.', 404);
        }

        if (($asset->metadata['is_system'] ?? false) === true) {

            return $this->failure('ASSET_SYSTEM_PROTECTED', 'امکان حذف دائمی فایل سیستمی وجود ندارد.', 409);
        }

        try {
            $hasAvatarReference = $library === 'user'
                && DB::table('users')->where('id', $userId)->where('avatar_asset_id', $assetId)->exists();
            $hasReferences = $hasAvatarReference || ($library === 'site'
                ? SiteMediaUsage::query()->where('tenant_id', $tenantId)->where('asset_id', $assetId)->exists()
                    || DB::table('site_media_watermark_presets')->where('tenant_id', $tenantId)->where('logo_asset_id', $assetId)->exists()
                : DB::table('user_media_watermark_presets')->where('tenant_id', $tenantId)
                    ->where('owner_user_id', $userId)->where('logo_asset_id', $assetId)->exists());
        } catch (Throwable $exception) {
            Log::warning('Media purge reference lookup failed.', [
                'request_id' => $request->attributes->get('request_id'),
                'library' => $library,
                'asset_id' => $assetId,
                'exception' => $exception::class,
            ]);

            return $this->failure('ASSET_USAGE_LOOKUP_FAILED', 'بررسی وابستگی‌های فایل انجام نشد؛ حذف دائمی متوقف شد.', 503);
        }

        if ($hasReferences) {

            return $this->failure('ASSET_PURGE_BLOCKED', 'تا زمان تعیین تکلیف محل‌های استفاده و وابستگی‌های فایل، حذف دائمی مجاز نیست.', 409);
        }

        $settings = $this->getOrCreateSettings($tenantId, $library, $userId);
        $retentionDays = max(1, (int) ($settings->trash_retention_days ?? 30));
        $eligibleAt = $asset->deleted_at?->copy()->addDays($retentionDays) ?? now();
        $scheduledAt = $eligibleAt->isFuture() ? $eligibleAt : now();

        PurgeMediaAsset::dispatch(
            $library,
            $tenantId,
            $userId,
            $assetId,
            $request->attributes->get('request_id'),
        )->delay($scheduledAt);

        $this->recordAudit($library, $tenantId, $userId, $assetId, null, 'asset.purge_scheduled', $request, [
            'retention_days' => $retentionDays,
            'scheduled_at' => $scheduledAt->toISOString(),
        ]);

        return response()->json([
            'message' => 'درخواست حذف دائمی ثبت شد و پس از پایان دوره نگهداری اجرا می‌شود.',
            'purge_scheduled_at' => $scheduledAt->toISOString(),
        ], 202);
    }

    public function restore(Request $request, string $library, int|string $assetId, CurrentAccount $accounts): JsonResponse
    {
        $assetId = (int) $assetId;
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($library);

        /**
         * @var array{
         *     asset: SiteMediaAsset|UserMediaAsset|null,
         *     error: string|null
         * } $result
         */
        $result = DB::transaction(function () use ($library, $tenantId, $userId, $assetId, $request): array {

            if ($library === 'user') {
                $user = DB::table('users')
                    ->where('id', $userId)
                    ->lockForUpdate()
                    ->first();

                if ($user === null) {

                    return ['asset' => null, 'error' => 'ASSET_NOT_FOUND'];
                }
            }

            $asset = $this->assets($library, $tenantId, $userId)
                ->withTrashed()
                ->lockForUpdate()
                ->find($assetId);

            if ($asset === null || ! $asset->trashed()) {

                return ['asset' => null, 'error' => 'ASSET_NOT_FOUND'];
            }

            $restoreError = $this->restorableAssetError($library, $tenantId, $userId, $asset);

            if ($restoreError !== null) {

                return ['asset' => null, 'error' => $restoreError];
            }

            if (! $asset->restore()) {

                return ['asset' => null, 'error' => 'ASSET_RESTORE_FAILED'];
            }

            $this->recordAudit($library, $tenantId, $userId, $assetId, null, 'asset.restored', $request);

            return ['asset' => $asset, 'error' => null];
        });

        if ($result['error'] !== null) {

            return match ($result['error']) {
                'ASSET_NOT_FOUND' => $this->failure('ASSET_NOT_FOUND', 'فایل حذف‌شده پیدا نشد.', 404),
                'ASSET_FILE_MISSING' => $this->failure('ASSET_FILE_MISSING', 'فایل ذخیره‌شده در دسترس نیست و بازیابی انجام نشد.', 409),
                'ASSET_DERIVATIVE_MISSING' => $this->failure('ASSET_DERIVATIVE_MISSING', 'نسخه WebP تصویر در دسترس نیست و بازیابی انجام نشد.', 409),
                'ASSET_RETENTION_EXPIRED' => $this->failure('ASSET_RETENTION_EXPIRED', 'مهلت ۳۰ روزه بازیابی این فایل به پایان رسیده است.', 410),
                'ASSET_RESTORE_FAILED' => $this->failure('ASSET_RESTORE_FAILED', 'بازیابی فایل در پایگاه داده انجام نشد.', 409),
                default => $this->failure('MEDIA_RESTORE_FAILED', 'بازیابی فایل انجام نشد.', 500),
            };
        }

        $asset = $result['asset'];

        if ($asset === null) {

            return $this->failure('MEDIA_RESTORE_FAILED', 'بازیابی فایل انجام نشد.', 500);
        }

        return response()->json([
            'message' => 'فایل با موفقیت بازیابی شد.',
            'asset' => $this->assetPayload($asset, $library),
        ]);
    }

    /**
     * Verify every stored object required by an asset before restoring it.
     */
    private function restorableAssetError(
        string $library,
        string $tenantId,
        int $userId,
        SiteMediaAsset|UserMediaAsset $asset,
    ): ?string {
        $settings = $this->getOrCreateSettings($tenantId, $library, $userId);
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
            ->where('tenant_id', $tenantId)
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

    public function folders(Request $request, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId] = $this->identity($request, $accounts);
        abort_unless($this->library($request) === 'site', 404);
        $folders = SiteMediaFolder::query()
            ->where('tenant_id', $tenantId)
            ->orderBy('parent_id')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'parent_id', 'name', 'slug', 'sort_order']);

        return response()->json(['folders' => $folders]);
    }

    public function createFolder(Request $request, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($request);
        abort_unless($library === 'site', 404);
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

        $folder = SiteMediaFolder::query()->create($attributes);
        $this->recordAudit('site', $tenantId, $userId, null, (int) $folder->id, 'folder.created', $request, [
            'name' => $name,
        ]);

        return response()->json(['message' => 'پوشه با موفقیت ایجاد شد.', 'folder' => $folder], 201);
    }

    public function deleteFolder(Request $request, string $library, int|string $folderId, CurrentAccount $accounts): JsonResponse
    {
        $folderId = (int) $folderId;
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($library);
        abort_unless($library === 'site', 404);
        $folder = $this->folder('site', $tenantId, $userId, $folderId);

        if ($folder === null) {

            return $this->failure('FOLDER_NOT_FOUND', 'پوشه موردنظر پیدا نشد.', 404);
        }

        if ($folder->is_system) {

            return $this->failure('FOLDER_SYSTEM_PROTECTED', 'امکان حذف پوشه سیستمی وجود ندارد.', 409);
        }
        $hasAssets = $this->assets('site', $tenantId, $userId)->where('folder_id', $folderId)->exists();
        $hasChildren = SiteMediaFolder::query()->where('tenant_id', $tenantId)->where('parent_id', $folderId)->exists();

        if ($hasAssets || $hasChildren) {

            return $this->failure('FOLDER_NOT_EMPTY', 'ابتدا فایل‌ها و زیرپوشه‌های این پوشه را تعیین تکلیف کنید.', 409);
        }
        $folder->delete();
        $this->recordAudit('site', $tenantId, $userId, null, $folderId, 'folder.deleted', $request, [
            'name' => $folder->name,
        ]);

        return response()->json(['message' => 'پوشه با موفقیت حذف شد.']);
    }

    public function settings(Request $request, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($request);
        $settings = $this->getOrCreateSettings($tenantId, $library, $userId);

        return response()->json(['settings' => $this->settingsPayload($settings)]);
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
            'max_image_bytes' => ['sometimes', 'integer', 'min:1024', 'max:104857600'],
            'max_video_bytes' => ['sometimes', 'integer', 'min:1024', 'max:104857600'],
            'max_audio_bytes' => ['sometimes', 'integer', 'min:1024', 'max:104857600'],
            'max_document_bytes' => ['sometimes', 'integer', 'min:1024', 'max:104857600'],
            'max_font_bytes' => ['sometimes', 'integer', 'min:1024', 'max:104857600'],
            'min_image_ppi' => ['sometimes', 'integer', 'min:1', 'max:600'],
            'max_image_ppi' => ['sometimes', 'integer', 'min:1', 'max:600'],
            'max_gif_frames' => ['sometimes', 'integer', 'min:2', 'max:500'],
            'trash_retention_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'use_date_path' => ['sometimes', 'boolean'],
            'allowed_mimes' => ['sometimes', 'array', 'max:40'],
            'allowed_mimes.*' => ['string', 'max:127', 'distinct'],
        ]);

        if (isset($validated['allowed_mimes'])) {
            $invalidMimes = array_diff($validated['allowed_mimes'], array_keys(self::MIME_EXTENSIONS));

            if ($invalidMimes !== []) {

                return $this->failure('SETTING_MIME_NOT_ALLOWED', 'یکی از فرمت‌های انتخاب‌شده قابل پشتیبانی نیست.', 422);
            }
            $validated['allowed_mimes'] = json_encode(array_values(array_unique($validated['allowed_mimes'])), JSON_THROW_ON_ERROR);
        }
        $library = $this->library($request);
        $currentSettings = $this->getOrCreateSettings($tenantId, $library, $userId);
        $minPpi = (int) ($validated['min_image_ppi'] ?? $currentSettings->min_image_ppi);
        $maxPpi = (int) ($validated['max_image_ppi'] ?? $currentSettings->max_image_ppi);

        if ($minPpi > $maxPpi) {

            return $this->failure('IMAGE_PPI_POLICY_INVALID', 'حداقل PPI نمی‌تواند از حداکثر PPI بیشتر باشد.', 422);
        }
        DB::table($this->settingsTable($library))->updateOrInsert(
            $this->settingsScope($library, $tenantId, $userId),
            [...$validated, 'updated_at' => now()],
        );
        $this->recordAudit($library, $tenantId, $userId, null, null, 'media.settings.updated', $request, [
            'changed_fields' => array_keys($validated),
        ]);

        return response()->json(['message' => 'تنظیمات گالری با موفقیت ذخیره شد.', 'settings' => $this->settingsPayload($this->getOrCreateSettings($tenantId, $library, $userId))]);
    }

    /** @return array<string, mixed> */
    private function settingsPayload(\stdClass $settings): array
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
    private function defaultAllowedMimes(): array
    {
        return array_keys(self::MIME_EXTENSIONS);
    }

    private function verifyStoredFile(string $path, string $expectedChecksum, int $expectedBytes): bool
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

    private function mediaCategory(string $mime): string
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
    private function imagePpi(string $path, string $mime): array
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
    private function jpegPpi(string $path): array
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

    private function parseRational(mixed $value): ?float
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
            ? SiteMediaAsset::query()->where('tenant_id', $tenantId)->where('processing_status', '<>', 'transfer_pending')
            : UserMediaAsset::query()->where('tenant_id', $tenantId)->where('owner_user_id', $userId)->where('processing_status', '<>', 'transfer_pending');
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
    private function convertAnimatedGifToWebp(string $path, int $maxWidth, int $maxHeight, int $quality, int $maxFrames): array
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

    private function isAnimatedWebp(string $contents): bool
    {
        return substr_count($contents, 'ANMF') > 1 && str_contains($contents, 'ANIM');
    }

    private function getOrCreateSettings(string $tenantId, string $library, int $userId): \stdClass
    {
        $table = $this->settingsTable($library);
        $scope = $this->settingsScope($library, $tenantId, $userId);
        DB::table($table)->insertOrIgnore([
            ...$scope,
            'allowed_mimes' => json_encode($this->defaultAllowedMimes(), JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table($table)->where($scope)->first()
            ?? throw new \RuntimeException('Media library settings could not be initialized.');
    }

    private function settingsTable(string $library): string
    {
        return $library === 'site' ? 'site_media_library_settings' : 'user_media_library_settings';
    }

    /** @return array{tenant_id: string, owner_user_id?: int} */
    private function settingsScope(string $library, string $tenantId, int $userId): array
    {
        return $library === 'site'
            ? ['tenant_id' => $tenantId]
            : ['tenant_id' => $tenantId, 'owner_user_id' => $userId];
    }

    /**
     * @param array{owner_user_id?: int|null, owner_name?: string|null, usage_count?: int, usage_status?: string} $ownership
     * @return array<string, mixed>
     */
    private function assetPayload(SiteMediaAsset|UserMediaAsset $asset, string $library, array $ownership = []): array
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

    private function isAnimatedMediaAsset(SiteMediaAsset|UserMediaAsset $asset): bool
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
    private function assetOwnershipMetadata(array $assets, string $library): array
    {
        if ($assets === []) {

            return [];
        }

        $firstAsset = reset($assets);
        $tenantId = (string) $firstAsset->tenant_id;
        $assetIds = array_values(array_map(static fn (SiteMediaAsset|UserMediaAsset $asset): int => (int) $asset->id, $assets));
        $ownerIds = [];
        $usageCounts = [];
        $lineageOwners = [];

        if ($library === 'site') {
            $lineages = DB::table('media_asset_transfer_lineages')
                ->where('tenant_id', $tenantId)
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
                ->where('tenant_id', $tenantId)
                ->whereIn('asset_id', $assetIds)
                ->select('asset_id')
                ->selectRaw('COUNT(*) as usage_count')
                ->groupBy('asset_id')
                ->pluck('usage_count', 'asset_id')
                ->all();

            if (DB::getSchemaBuilder()->hasTable('site_media_watermark_presets')) {
                $watermarkCounts = DB::table('site_media_watermark_presets')
                    ->where('tenant_id', $tenantId)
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
                    ->where('tenant_id', $tenantId)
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
    private function recordAudit(
        string $library,
        string $tenantId,
        int $userId,
        ?int $assetId,
        ?int $folderId,
        string $action,
        Request $request,
        array $metadata = [],
        ?int $ownerId = null,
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

        $event['owner_user_id'] = $ownerId ?? $userId;
        DB::table('user_media_audit_events')->insert($event);
    }

    /** @param array<string, mixed> $details */
    private function scanForMalware(
        string $sourcePath,
        string $contents,
        string $library,
        string $tenantId,
        int $actorUserId,
        Request $request,
    ): ?JsonResponse {
        try {
            $requestId = $request->attributes->get('request_id');
            $result = app(MalwareScanService::class)->scan(
                $sourcePath,
                $library,
                $tenantId,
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

    private function failure(string $code, string $message, int $status, array $details = []): JsonResponse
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
