<?php

declare(strict_types=1);

namespace App\Http\Controllers\Asset;

use App\Http\Controllers\Controller;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Imagick;
use ImagickDraw;
use ImagickPixel;
use Modules\Identity\Application\Account\CurrentAccount;
use Throwable;

final class MediaImageOperationsController extends Controller
{
    public function crop(Request $request, string $library, int $assetId, CurrentAccount $accounts): JsonResponse
    {
        $validated = $request->validate([
            'x' => ['required', 'integer', 'min:0'],
            'y' => ['required', 'integer', 'min:0'],
            'width' => ['required', 'integer', 'min:1'],
            'height' => ['required', 'integer', 'min:1'],
            'operation' => ['required', 'in:save,save_and_copy'],
        ]);

        return $this->operate($request, $library, $assetId, $accounts, function (object $asset, string $contents) use ($validated, $library): array {
            $settingsQuery = DB::table($library === 'site' ? 'site_media_library_settings' : 'user_media_library_settings')
                ->where('tenant_id', (string) $asset->tenant_id);
            if ($library === 'user') {
                $settingsQuery->where('owner_user_id', (int) $asset->owner_user_id);
            }
            $settings = $settingsQuery->first();
            if ($settings === null) {
                throw new DomainException('تنظیمات کتابخانه رسانه در دسترس نیست.');
            }
            $policyRow = DB::table('site_media_processing_settings')->where('tenant_id', (string) $asset->tenant_id)->first();
            $policy = $policyRow === null ? [] : json_decode((string) $policyRow->configuration, true, 512, JSON_THROW_ON_ERROR);
            $imagePolicy = $policy['media_types']['images'] ?? [];
            if (($imagePolicy['enabled'] ?? true) !== true || ($imagePolicy['crop']['enabled'] ?? true) !== true) {
                throw new DomainException('ابزار برش تصویر توسط سیاست رسانه غیرفعال شده است.');
            }
            $cropPolicy = $imagePolicy['crop'] ?? [];
            if (($cropPolicy['mode'] ?? 'free') === 'fixed' && ($cropPolicy['aspect_ratio'] ?? 'original') !== 'original') {
                [$ratioWidth, $ratioHeight] = array_map('floatval', explode(':', (string) $cropPolicy['aspect_ratio'], 2));
                $requestedRatio = $validated['width'] / $validated['height'];
                if ($ratioHeight <= 0 || abs($requestedRatio - ($ratioWidth / $ratioHeight)) > 0.02) {
                    throw new DomainException('نسبت ابعاد برش با سیاست ثابت رسانه مطابقت ندارد.');
                }
            }
            if ($validated['width'] > (int) $settings->max_image_width || $validated['height'] > (int) $settings->max_image_height) {
                throw new DomainException('ابعاد برش از سقف تنظیم‌شده برای این کتابخانه بیشتر است.');
            }
            $image = new Imagick;
            if (! $image->readImageBlob($contents)) {
                throw new DomainException('تصویر قابل خواندن نیست.');
            }

            $frames = $image->coalesceImages();
            foreach ($frames as $frame) {
                $frameWidth = $frame->getImageWidth();
                $frameHeight = $frame->getImageHeight();
                if ($frameWidth < $validated['x'] + $validated['width'] || $frameHeight < $validated['y'] + $validated['height']) {
                    $frames->clear();
                    $image->clear();
                    throw new DomainException('محدوده برش خارج از ابعاد تصویر است.');
                }
                $frame->cropImage($validated['width'], $validated['height'], $validated['x'], $validated['y']);
                $frame->setImagePage($validated['width'], $validated['height'], 0, 0);
                $frame->setImageFormat('webp');
                $frame->setImageCompressionQuality((int) $settings->webp_quality);
            }

            $output = $frames->getImagesBlob();
            $width = $validated['width'];
            $height = $validated['height'];
            $frames->clear();
            $image->clear();

            return [$output, $width, $height, 'image/webp'];
        }, $validated['operation'], true);
    }

    public function watermark(Request $request, string $library, int $assetId, CurrentAccount $accounts): JsonResponse
    {
        // User Media can receive watermarked files, but cannot apply a watermark.
        abort_unless($library === 'site', 404);

        $validated = $request->validate([
            'preset_id' => ['required', 'integer', 'min:1'],
        ]);

        return $this->operate($request, $library, $assetId, $accounts, function (object $asset, string $contents) use ($validated): array {
            $tenantId = (string) $asset->tenant_id;
            $settingsQuery = DB::table('site_media_library_settings')->where('tenant_id', $tenantId);
            $settings = $settingsQuery->first();
            if ($settings === null) {
                throw new DomainException('تنظیمات کتابخانه رسانه در دسترس نیست.');
            }
            $policyRow = DB::table('site_media_processing_settings')->where('tenant_id', $tenantId)->first();
            $policy = $policyRow === null ? [] : json_decode((string) $policyRow->configuration, true, 512, JSON_THROW_ON_ERROR);
            $imagePolicy = $policy['media_types']['images'] ?? [];
            if (($imagePolicy['enabled'] ?? true) !== true
                || ($imagePolicy['processing']['enabled'] ?? true) !== true
                || ($imagePolicy['processing']['watermark']['enabled'] ?? true) !== true) {
                throw new DomainException('واترمارک تصاویر توسط سیاست پردازش رسانه غیرفعال شده است.');
            }
            $presetQuery = DB::table('site_media_watermark_presets')
                ->where('id', $validated['preset_id'])
                ->where('tenant_id', $tenantId);
            $preset = $presetQuery->first();
            if ($preset === null) {
                throw new DomainException('قالب واترمارک در دسترس نیست.');
            }

            $config = json_decode((string) $preset->config, true);
            if (! is_array($config)) {
                throw new DomainException('تنظیمات قالب واترمارک معتبر نیست.');
            }

            $image = new Imagick;
            if (! $image->readImageBlob($contents)) {
                throw new DomainException('تصویر قابل خواندن نیست.');
            }
            $frames = $image->coalesceImages();
            $level = strtolower(str_replace([' ', '-'], '_', (string) $preset->level));
            if (! in_array($level, ['random', 'hard', 'light', 'super_light'], true)) {
                throw new DomainException('سطح واترمارک معتبر نیست.');
            }
            $watermarkMode = $imagePolicy['processing']['watermark']['mode'] ?? 'soft';
            $defaults = match ($watermarkMode) {
                'hard' => ['opacity' => 0.82, 'scale' => 0.32, 'tile' => true],
                'medium' => ['opacity' => 0.48, 'scale' => 0.22, 'tile' => false],
                default => ['opacity' => 0.18, 'scale' => 0.12, 'tile' => false],
            };
            $opacity = max(0.01, min(1.0, (float) ($config['opacity'] ?? $defaults['opacity'])));
            $scale = max(0.04, min(0.5, (float) ($config['scale'] ?? $defaults['scale'])));
            $rotation = max(-180, min(180, (float) ($config['rotation'] ?? 0)));
            $margin = max(4, min(200, (int) ($config['edge_padding'] ?? $config['margin'] ?? 24)));
            $spacing = max(20, min(1000, (int) ($config['tile_spacing'] ?? 180)));
            $tile = (bool) ($config['tile'] ?? $defaults['tile']);
            $randomSeed = random_int(1, PHP_INT_MAX);
            $anchors = ['top-left', 'top-right', 'bottom-left', 'bottom-right', 'center'];
            $position = $level === 'random'
                ? $anchors[$randomSeed % count($anchors)]
                : (string) ($config['placement'] ?? $config['position'] ?? 'bottom-right');
            if (! in_array($position, $anchors, true)) {
                throw new DomainException('جایگاه واترمارک معتبر نیست.');
            }

            $logoBytes = null;
            if ($preset->kind === 'image' && $preset->logo_asset_id !== null) {
                $logoQuery = DB::table('site_media_assets')
                    ->where('id', $preset->logo_asset_id)
                    ->where('tenant_id', $tenantId)
                    ->whereNull('deleted_at');
                $logo = $logoQuery->first();
                if ($logo === null) {
                    throw new DomainException('تصویر لوگوی واترمارک در دسترس نیست.');
                }
                $logoBytes = Storage::disk((string) $logo->storage_disk)->get((string) $logo->original_path);
            }
            if (! in_array((string) $preset->kind, ['text', 'image'], true)) {
                throw new DomainException('نوع واترمارک معتبر نیست.');
            }
            if ($preset->kind === 'image' && ! is_string($logoBytes)) {
                throw new DomainException('لوگوی واترمارک تعریف نشده است.');
            }

            foreach ($frames as $frame) {
                $w = $frame->getImageWidth();
                $h = $frame->getImageHeight();
                if ($preset->kind === 'image') {
                    $mark = new Imagick;
                    $mark->readImageBlob($logoBytes);
                    $mark->setImageFormat('png');
                    $mark->resizeImage(max(24, (int) ($w * $scale)), 0, Imagick::FILTER_LANCZOS, 1);
                    $mark->evaluateImage(Imagick::EVALUATE_MULTIPLY, $opacity, Imagick::CHANNEL_ALPHA);
                    if ($rotation !== 0.0) {
                        $mark->rotateImage(new ImagickPixel('transparent'), $rotation);
                    }
                    $mw = $mark->getImageWidth();
                    $mh = $mark->getImageHeight();
                    if ($tile) {
                        for ($py = $margin; $h > $py + $mh; $py += max($spacing, $mh + $margin)) {
                            for ($px = $margin; $w > $px + $mw; $px += max($spacing, $mw + $margin)) {
                                $frame->compositeImage($mark, Imagick::COMPOSITE_OVER, $px, $py);
                            }
                        }
                    } else {
                        [$px, $py] = $this->position($position, $w, $h, $mw, $mh, $margin);
                        $frame->compositeImage($mark, Imagick::COMPOSITE_OVER, $px, $py);
                    }
                    $mark->clear();
                } else {
                    $text = trim((string) $preset->text);
                    if ($text === '') {
                        throw new DomainException('متن واترمارک خالی است.');
                    }
                    $draw = new ImagickDraw;
                    $draw->setFont('DejaVu-Sans');
                    $draw->setFontSize(max(10, min(160, (int) ($config['font_size'] ?? max(18, (int) ($w * $scale * 0.55))))));
                    $color = (string) ($config['color'] ?? '#ffffff');
                    if (! preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                        throw new DomainException('رنگ واترمارک معتبر نیست.');
                    }
                    $draw->setFillColor(new ImagickPixel($color));
                    $draw->setFillOpacity($opacity);
                    $metrics = $frame->queryFontMetrics($draw, $text);
                    $tw = (int) ceil($metrics['textWidth']);
                    $th = (int) ceil($metrics['textHeight']);
                    if ($tile) {
                        for ($py = $margin; $h > $py + $th; $py += $spacing) {
                            for ($px = $margin; $w > $px + $tw; $px += $spacing) {
                                $frame->annotateImage($draw, $px, $py + $th, $rotation, $text);
                            }
                        }
                    } else {
                        [$px, $py] = $this->position($position, $w, $h, $tw, $th, $margin);
                        $frame->annotateImage($draw, $px, $py + $th, $rotation, $text);
                    }
                    $draw->clear();
                }
                $frame->setImageFormat('webp');
                $frame->setImageCompressionQuality((int) $settings->webp_quality);
            }

            $output = $frames->getImagesBlob();
            $width = $image->getImageWidth();
            $height = $image->getImageHeight();
            $frames->clear();
            $image->clear();

            return [$output, $width, $height, 'image/webp', (string) $preset->id, (string) $preset->name, (string) $preset->level, ($level === 'random' ? $randomSeed : null), (int) $preset->config_version];
        }, 'derivative');
    }

    private function operate(Request $request, string $library, int $assetId, CurrentAccount $accounts, callable $processor, string $operation = 'save', bool $enforceSingleUsage = false): JsonResponse
    {
        if (! in_array($library, ['site', 'user'], true)) {
            return response()->json(['message' => 'کتابخانه نامعتبر است.'], 404);
        }
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        if ($account === null) {
            return response()->json(['message' => 'حساب کاربری معتبر نیست.'], 403);
        }
        $tenantId = (string) $account->tenant_id;
        $userId = (int) $request->user()->getAuthIdentifier();
        $table = $library === 'site' ? 'site_media_assets' : 'user_media_assets';
        $versionTable = $library === 'site' ? 'site_media_asset_versions' : 'user_media_asset_versions';
        $derivativeTable = $library === 'site' ? 'site_media_derivatives' : 'user_media_derivatives';
        $auditTable = $library === 'site' ? 'site_media_audit_events' : 'user_media_audit_events';
        $query = DB::table($table)->where('tenant_id', $tenantId)->where('id', $assetId)->whereNull('deleted_at');
        if ($library === 'user') {
            $query->where('owner_user_id', $userId);
        }
        $asset = $query->first();
        if ($asset === null) {
            return response()->json(['message' => 'رسانه پیدا نشد.'], 404);
        }
        if (! str_starts_with((string) $asset->mime_type, 'image/')) {
            return response()->json(['message' => 'این عملیات فقط برای تصویر پشتیبانی می‌شود.'], 422);
        }

        $storedPath = null;
        try {
            $disk = (string) $asset->storage_disk;
            $source = Storage::disk($disk)->get((string) $asset->original_path);
            $processed = $processor($asset, $source);
            [$bytes, $width, $height, $mime] = $processed;
            if ($bytes === '' || substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WEBP') {
                throw new DomainException('خروجی WebP معتبر تولید نشد.');
            }
            $checksum = hash('sha256', $bytes);
            $storedPath = dirname((string) $asset->original_path).'/'.Str::random(40).'.webp';
            if (! Storage::disk($disk)->put($storedPath, $bytes)) {
                throw new DomainException('ذخیره تصویر پردازش‌شده ناموفق بود.');
            }

            $resultAssetId = DB::transaction(function () use ($request, $library, $operation, $asset, $assetId, $table, $versionTable, $derivativeTable, $auditTable, $tenantId, $userId, $disk, $storedPath, $bytes, $checksum, $width, $height, $mime, $processed, $enforceSingleUsage): int {
                $locked = DB::table($table)->where('tenant_id', $tenantId)->where('id', $assetId)->lockForUpdate()->first();
                if ($locked === null) {
                    throw new DomainException('رسانه در حین پردازش تغییر کرده است.');
                }
                if ($library === 'site' && $enforceSingleUsage) {
                    $usageCount = DB::table('site_media_usages')->where('tenant_id', $tenantId)->where('asset_id', $assetId)->count();
                    if ($usageCount > 1) {
                        throw new DomainException('ویرایش تصویر با بیش از یک محل استفاده فعال مجاز نیست.');
                    }
                }
                $targetId = $assetId;
                $action = 'asset.crop.saved';
                if ($operation === 'derivative') {
                    $targetId = $assetId;
                    $action = 'asset.watermark.applied';
                } elseif ($operation === 'save_and_copy') {
                    $newAttributes = [
                        'tenant_id' => $tenantId,
                        'original_name' => $asset->original_name,
                        'mime_type' => $mime,
                        'extension' => 'webp',
                        'byte_size' => strlen($bytes),
                        'checksum_sha256' => $checksum,
                        'width' => $width,
                        'height' => $height,
                        'storage_disk' => $disk,
                        'original_path' => $storedPath,
                        'processing_status' => 'ready',
                        'metadata' => $asset->metadata,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                    if ($library === 'site') {
                        $newAttributes['uploaded_by_user_id'] = $userId;
                    } else {
                        $newAttributes['owner_user_id'] = $userId;
                    }
                    $newId = (int) DB::table($table)->insertGetId($newAttributes);
                    $versionAttributes = [
                        'tenant_id' => $tenantId,
                        'asset_id' => $newId,
                        'version_number' => 1,
                        'storage_disk' => $disk,
                        'original_path' => $storedPath,
                        'checksum_sha256' => $checksum,
                        'byte_size' => strlen($bytes),
                        'created_at' => now(),
                    ];
                    if ($library === 'site') {
                        $versionAttributes['created_by_user_id'] = $userId;
                    } else {
                        $versionAttributes['owner_user_id'] = $userId;
                    }
                    DB::table($versionTable)->insert($versionAttributes);
                    $targetId = $newId;
                    $action = 'asset.crop.copied';
                } elseif ($operation !== 'derivative') {
                    $nextVersion = (int) DB::table($versionTable)->where('tenant_id', $tenantId)->where('asset_id', $assetId)->max('version_number') + 1;
                    $versionAttributes = [
                        'tenant_id' => $tenantId,
                        'asset_id' => $assetId,
                        'version_number' => $nextVersion,
                        'storage_disk' => (string) $asset->storage_disk,
                        'original_path' => (string) $asset->original_path,
                        'checksum_sha256' => (string) $asset->checksum_sha256,
                        'byte_size' => (int) $asset->byte_size,
                        'created_at' => now(),
                    ];
                    if ($library === 'site') {
                        $versionAttributes['created_by_user_id'] = $userId;
                    } else {
                        $versionAttributes['owner_user_id'] = $userId;
                    }
                    DB::table($versionTable)->insert($versionAttributes);
                    DB::table($table)->where('id', $assetId)->where('tenant_id', $tenantId)->update([
                        'original_path' => $storedPath,
                        'mime_type' => $mime,
                        'extension' => 'webp',
                        'byte_size' => strlen($bytes),
                        'checksum_sha256' => $checksum,
                        'width' => $width,
                        'height' => $height,
                        'updated_at' => now(),
                    ]);
                    $targetId = $assetId;
                    $action = 'asset.crop.saved';
                }

                $derivativeAttributes = [
                    'tenant_id' => $tenantId,
                    'asset_id' => $targetId,
                    'version_id' => null,
                    'variant' => $operation === 'derivative' ? 'watermarked' : 'cropped',
                    'mime_type' => $mime,
                    'width' => $width,
                    'height' => $height,
                    'storage_disk' => $disk,
                    'storage_path' => $storedPath,
                    'checksum_sha256' => $checksum,
                    'watermark_preset_key' => $operation === 'derivative' ? (string) $processed[4] : null,
                    'status' => 'ready',
                    'created_at' => now(),
                ];
                if ($library === 'user') {
                    $derivativeAttributes['owner_user_id'] = $userId;
                }
                DB::table($derivativeTable)->insert($derivativeAttributes);

                $audit = [
                    'tenant_id' => $tenantId,
                    'actor_user_id' => $userId,
                    'asset_id' => $targetId,
                    'action' => $action,
                    'request_id' => $request->attributes->get('request_id'),
                    'metadata' => json_encode(['source_asset_id' => $assetId, 'width' => $width, 'height' => $height, 'checksum_sha256' => $checksum, 'preset_id' => $processed[4] ?? null, 'preset_name' => $processed[5] ?? null, 'preset_level' => $processed[6] ?? null, 'random_seed' => $processed[7] ?? null, 'config_version' => $processed[8] ?? null], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ];
                if ($library === 'user') {
                    $audit['owner_user_id'] = $userId;
                }
                DB::table($auditTable)->insert($audit);

                return $targetId;
            });

            return response()->json(['message' => 'پردازش تصویر با موفقیت انجام شد.', 'asset_id' => $resultAssetId, 'operation' => $operation, 'width' => $width, 'height' => $height, 'checksum_sha256' => $checksum], 200);
        } catch (DomainException $exception) {
            $this->cleanupStoredPath($storedPath, (string) $asset->storage_disk, $assetId, $request);

            return response()->json([
                'error' => [
                    'code' => 'MEDIA_IMAGE_OPERATION_REJECTED',
                    'message' => $exception->getMessage(),
                    'request_id' => $request->attributes->get('request_id'),
                ],
            ], 422);
        } catch (Throwable $exception) {
            $this->cleanupStoredPath($storedPath, (string) $asset->storage_disk, $assetId, $request);

            throw $exception;
        }
    }

    private function cleanupStoredPath(?string $storedPath, string $disk, int $assetId, Request $request): void
    {
        if ($storedPath === null) {
            return;
        }

        try {
            $storage = Storage::disk($disk);
            if ($storage->exists($storedPath) && ! $storage->delete($storedPath)) {
                Log::warning('Failed to remove a partial media image derivative.', [
                    'request_id' => $request->attributes->get('request_id'),
                    'asset_id' => $assetId,
                    'disk' => $disk,
                    'path' => $storedPath,
                ]);
            }
        } catch (Throwable $cleanupException) {
            Log::error('Media image derivative cleanup raised an exception.', [
                'request_id' => $request->attributes->get('request_id'),
                'asset_id' => $assetId,
                'disk' => $disk,
                'path' => $storedPath,
                'exception' => $cleanupException::class,
            ]);
        }
    }

    /** @return array{0:int,1:int} */
    private function position(string $position, int $width, int $height, int $markWidth, int $markHeight, int $margin): array
    {
        return match ($position) {
            'top-left' => [$margin, $margin],
            'top-right' => [$width - $markWidth - $margin, $margin],
            'bottom-left' => [$margin, $height - $markHeight - $margin],
            'center' => [intdiv($width - $markWidth, 2), intdiv($height - $markHeight, 2)],
            default => [$width - $markWidth - $margin, $height - $markHeight - $margin],
        };
    }
}
