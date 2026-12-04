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
use Modules\Asset\Application\Services\ApplyMediaVideoWatermark;
use Modules\Asset\Application\Services\CropMediaVideo;
use Modules\Identity\Application\Account\CurrentAccount;
use Throwable;

final class MediaVideoOperationsController extends Controller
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

        $assetQuery = DB::table($table)
            ->where('tenant_id', $tenantId)
            ->where('id', $assetId)
            ->whereNull('deleted_at');
        if ($library === 'user') {
            $assetQuery->where('owner_user_id', $userId);
        }
        $asset = $assetQuery->first();

        if ($asset === null) {
            return response()->json(['message' => 'رسانه پیدا نشد.'], 404);
        }
        if (! in_array((string) $asset->mime_type, ['video/mp4', 'video/webm'], true)) {
            return response()->json(['message' => 'عملیات برش فقط برای ویدئوی MP4 و WebM پشتیبانی می‌شود.'], 422);
        }

        $settingsQuery = DB::table($library === 'site' ? 'site_media_library_settings' : 'user_media_library_settings')
            ->where('tenant_id', $tenantId);
        if ($library === 'user') {
            $settingsQuery->where('owner_user_id', $userId);
        }
        $settings = $settingsQuery->first();
        if ($settings === null) {
            return response()->json(['message' => 'تنظیمات کتابخانه رسانه در دسترس نیست.'], 422);
        }

        $policyRow = DB::table('site_media_processing_settings')->where('tenant_id', $tenantId)->first();
        $policy = $policyRow === null ? [] : json_decode((string) $policyRow->configuration, true, 512, JSON_THROW_ON_ERROR);
        $videoPolicy = $policy['media_types']['videos'] ?? [];
        $cropPolicy = $videoPolicy['crop'] ?? [];
        if (($videoPolicy['enabled'] ?? true) !== true || ($cropPolicy['enabled'] ?? true) !== true) {
            return response()->json(['message' => 'ابزار برش ویدئو توسط سیاست رسانه غیرفعال شده است.'], 422);
        }
        if (($cropPolicy['mode'] ?? 'free') === 'fixed' && ($cropPolicy['aspect_ratio'] ?? 'original') !== 'original') {
            [$ratioWidth, $ratioHeight] = array_map('floatval', explode(':', (string) $cropPolicy['aspect_ratio'], 2));
            $requestedRatio = $validated['width'] / $validated['height'];
            if ($ratioHeight <= 0 || abs($requestedRatio - ($ratioWidth / $ratioHeight)) > 0.02) {
                return response()->json(['message' => 'نسبت ابعاد برش با سیاست ثابت رسانه مطابقت ندارد.'], 422);
            }
        }

        $disk = (string) $asset->storage_disk;
        $storedPath = null;

        try {
            $source = Storage::disk($disk)->get((string) $asset->original_path);
            if (! is_string($source)) {
                throw new DomainException('خواندن فایل ویدئو برای برش ناموفق بود.');
            }

            $result = app(CropMediaVideo::class)->execute(
                $source,
                (string) $asset->extension,
                (int) $validated['x'],
                (int) $validated['y'],
                (int) $validated['width'],
                (int) $validated['height'],
                min((int) $settings->max_video_bytes, (int) $settings->max_file_bytes),
            );

            $bytes = $result['contents'];
            $mime = $result['mime_type'];
            $extension = $result['extension'];
            $width = $result['width'];
            $height = $result['height'];
            $checksum = hash('sha256', $bytes);
            $storedPath = dirname((string) $asset->original_path).'/'.Str::random(40).'.'.$extension;

            if (! Storage::disk($disk)->put($storedPath, $bytes)) {
                throw new DomainException('ذخیره ویدئوی برش‌خورده ناموفق بود.');
            }

            $resultAssetId = DB::transaction(function () use (
                $request,
                $library,
                $validated,
                $asset,
                $assetId,
                $table,
                $versionTable,
                $derivativeTable,
                $auditTable,
                $tenantId,
                $userId,
                $disk,
                $storedPath,
                $bytes,
                $checksum,
                $mime,
                $extension,
                $width,
                $height,
            ): int {
                $locked = DB::table($table)
                    ->where('tenant_id', $tenantId)
                    ->where('id', $assetId)
                    ->lockForUpdate()
                    ->first();
                if ($locked === null) {
                    throw new DomainException('رسانه در حین پردازش تغییر کرده است.');
                }

                if ($library === 'site') {
                    $usageCount = DB::table('site_media_usages')
                        ->where('tenant_id', $tenantId)
                        ->where('asset_id', $assetId)
                        ->count();
                    if ($usageCount > 1) {
                        throw new DomainException('ویرایش ویدئو با بیش از یک محل استفاده فعال مجاز نیست.');
                    }
                }

                $targetId = $assetId;
                $action = 'asset.video_crop.saved';

                if ($validated['operation'] === 'save_and_copy') {
                    $newAttributes = [
                        'tenant_id' => $tenantId,
                        'original_name' => $asset->original_name,
                        'mime_type' => $mime,
                        'extension' => $extension,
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
                        $newAttributes['folder_id'] = $asset->folder_id;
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
                    $action = 'asset.video_crop.copied';
                } else {
                    $nextVersion = (int) DB::table($versionTable)
                        ->where('tenant_id', $tenantId)
                        ->where('asset_id', $assetId)
                        ->max('version_number') + 1;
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
                    DB::table($table)
                        ->where('id', $assetId)
                        ->where('tenant_id', $tenantId)
                        ->update([
                            'original_path' => $storedPath,
                            'mime_type' => $mime,
                            'extension' => $extension,
                            'byte_size' => strlen($bytes),
                            'checksum_sha256' => $checksum,
                            'width' => $width,
                            'height' => $height,
                            'updated_at' => now(),
                        ]);
                }

                $derivativeAttributes = [
                    'tenant_id' => $tenantId,
                    'asset_id' => $targetId,
                    'version_id' => null,
                    'variant' => 'cropped_video',
                    'mime_type' => $mime,
                    'width' => $width,
                    'height' => $height,
                    'storage_disk' => $disk,
                    'storage_path' => $storedPath,
                    'checksum_sha256' => $checksum,
                    'watermark_preset_key' => null,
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
                    'metadata' => json_encode([
                        'source_asset_id' => $assetId,
                        'x' => (int) $validated['x'],
                        'y' => (int) $validated['y'],
                        'width' => $width,
                        'height' => $height,
                        'checksum_sha256' => $checksum,
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ];
                if ($library === 'user') {
                    $audit['owner_user_id'] = $userId;
                }
                DB::table($auditTable)->insert($audit);

                return $targetId;
            });

            return response()->json([
                'message' => 'برش ویدئو با موفقیت انجام شد.',
                'asset_id' => $resultAssetId,
                'operation' => $validated['operation'],
                'width' => $width,
                'height' => $height,
                'checksum_sha256' => $checksum,
            ]);
        } catch (DomainException $exception) {
            $this->cleanupStoredPath($storedPath, $disk, $assetId, $request);

            return response()->json([
                'error' => [
                    'code' => 'MEDIA_VIDEO_CROP_REJECTED',
                    'message' => $exception->getMessage(),
                    'request_id' => $request->attributes->get('request_id'),
                ],
            ], 422);
        } catch (Throwable $exception) {
            $this->cleanupStoredPath($storedPath, $disk, $assetId, $request);
            Log::error('Video crop operation failed.', [
                'request_id' => $request->attributes->get('request_id'),
                'asset_id' => $assetId,
                'exception' => $exception::class,
            ]);

            return response()->json([
                'error' => [
                    'code' => 'MEDIA_VIDEO_CROP_FAILED',
                    'message' => 'پردازش ویدئو انجام نشد؛ لطفاً دوباره تلاش کنید.',
                    'request_id' => $request->attributes->get('request_id'),
                ],
            ], 422);
        }
    }

    public function watermark(Request $request, string $library, int $assetId, CurrentAccount $accounts): JsonResponse
    {
        abort_unless($library === 'site', 404);
        $data = $request->validate(['preset_id' => ['required', 'integer', 'min:1']]);
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'حساب کاربری معتبر نیست.');
        $tenantId = (string) $account->tenant_id;
        $userId = (int) $request->user()->getAuthIdentifier();

        $asset = DB::table('site_media_assets')->where('tenant_id', $tenantId)->where('id', $assetId)->whereNull('deleted_at')->first();
        abort_if($asset === null, 404, 'رسانه پیدا نشد.');
        abort_unless(in_array((string) $asset->mime_type, ['video/mp4', 'video/webm'], true), 422, 'واترمارک فقط برای MP4 و WebM پشتیبانی می‌شود.');

        $settings = DB::table('site_media_library_settings')->where('tenant_id', $tenantId)->first();
        abort_if($settings === null, 422, 'تنظیمات کتابخانه رسانه در دسترس نیست.');
        $policyRow = DB::table('site_media_processing_settings')->where('tenant_id', $tenantId)->first();
        $policy = $policyRow === null ? [] : json_decode((string) $policyRow->configuration, true, 512, JSON_THROW_ON_ERROR);
        $video = $policy['media_types']['videos'] ?? [];
        $watermark = $video['processing']['watermark'] ?? [];
        abort_unless(($video['enabled'] ?? true) === true && ($video['processing']['enabled'] ?? true) === true && ($watermark['enabled'] ?? false) === true, 422, 'واترمارک ویدئو توسط سیاست پردازش رسانه غیرفعال است.');

        $preset = DB::table('site_media_watermark_presets')->where('tenant_id', $tenantId)->where('id', $data['preset_id'])->first();
        abort_if($preset === null, 422, 'قالب واترمارک در دسترس نیست.');
        $config = json_decode((string) $preset->config, true);
        abort_unless(is_array($config), 422, 'تنظیمات قالب واترمارک معتبر نیست.');

        $logoBytes = null;

        if ($preset->kind === 'image') {
            $logo = DB::table('site_media_assets')->where('tenant_id', $tenantId)->where('id', $preset->logo_asset_id)->whereNull('deleted_at')->where('mime_type', 'like', 'image/%')->first();
            abort_if($logo === null, 422, 'تصویر لوگوی واترمارک در دسترس نیست.');
            $logoBytes = Storage::disk((string) $logo->storage_disk)->get((string) $logo->original_path);
            abort_unless(is_string($logoBytes) && $logoBytes !== '', 422, 'فایل لوگوی واترمارک قابل خواندن نیست.');
        }

        $disk = (string) $asset->storage_disk;
        $storedPath = null;
        try {
            $source = Storage::disk($disk)->get((string) $asset->original_path);
            if (! is_string($source) || $source === '') {
                throw new DomainException('خواندن فایل ویدئو برای واترمارک ناموفق بود.');
            }

            $result = app(ApplyMediaVideoWatermark::class)->execute($source, (string) $asset->extension, [
                'id' => (int) $preset->id, 'name' => (string) $preset->name, 'kind' => (string) $preset->kind,
                'level' => (string) $preset->level, 'text' => $preset->text, 'config' => $config,
                'config_version' => (int) $preset->config_version,
            ], $logoBytes, (string) ($watermark['mode'] ?? 'soft'), min((int) $settings->max_video_bytes, (int) $settings->max_file_bytes));

            $checksum = hash('sha256', $result['contents']);
            $storedPath = dirname((string) $asset->original_path).'/'.Str::random(40).'.'.$result['extension'];

            if (! Storage::disk($disk)->put($storedPath, $result['contents'])) {
                throw new DomainException('ذخیره ویدئوی واترمارک‌شده ناموفق بود.');
            }

            DB::transaction(function () use ($request, $tenantId, $userId, $assetId, $disk, $storedPath, $result, $checksum): void {
                DB::table('site_media_derivatives')->insert([
                    'tenant_id' => $tenantId, 'asset_id' => $assetId, 'version_id' => null,
                    'variant' => 'watermarked_video', 'mime_type' => $result['mime_type'],
                    'width' => $result['width'], 'height' => $result['height'], 'storage_disk' => $disk,
                    'storage_path' => $storedPath, 'checksum_sha256' => $checksum,
                    'watermark_preset_key' => (string) $result['preset_id'], 'status' => 'ready', 'created_at' => now(),
                ]);
                DB::table('site_media_audit_events')->insert([
                    'tenant_id' => $tenantId, 'actor_user_id' => $userId, 'asset_id' => $assetId,
                    'action' => 'asset.video_watermark.applied', 'request_id' => $request->attributes->get('request_id'),
                    'metadata' => json_encode([
                        'preset_id' => $result['preset_id'], 'preset_name' => $result['preset_name'],
                        'preset_level' => $result['preset_level'], 'random_seed' => $result['random_seed'],
                        'config_version' => $result['config_version'], 'width' => $result['width'],
                        'height' => $result['height'], 'checksum_sha256' => $checksum,
                    ], JSON_THROW_ON_ERROR), 'created_at' => now(),
                ]);
            });

            return response()->json(['message' => 'واترمارک ویدئو اعمال شد و مشتق پردازش‌شده ثبت شد.', 'asset_id' => $assetId, 'variant' => 'watermarked_video', 'width' => $result['width'], 'height' => $result['height'], 'checksum_sha256' => $checksum]);
        } catch (Throwable $exception) {
            if ($storedPath !== null) {
                Storage::disk($disk)->delete($storedPath);
            }
            Log::error('Video watermark operation failed.', ['request_id' => $request->attributes->get('request_id'), 'asset_id' => $assetId, 'exception' => $exception::class]);

            if ($exception instanceof DomainException) {
                return response()->json(['error' => ['code' => 'MEDIA_VIDEO_WATERMARK_REJECTED', 'message' => $exception->getMessage()]], 422);
            }

            return response()->json(['error' => ['code' => 'MEDIA_VIDEO_WATERMARK_FAILED', 'message' => 'پردازش واترمارک ویدئو انجام نشد.']], 422);
        }
    }

    private function cleanupStoredPath(?string $path, string $disk, int $assetId, Request $request): void
    {
        if ($path === null) {
            return;
        }

        try {
            $storage = Storage::disk($disk);
            if ($storage->exists($path) && ! $storage->delete($path)) {
                Log::warning('Failed to remove a partial video crop output.', [
                    'request_id' => $request->attributes->get('request_id'),
                    'asset_id' => $assetId,
                    'disk' => $disk,
                    'path' => $path,
                ]);
            }
        } catch (Throwable $exception) {
            Log::error('Video crop output cleanup failed.', [
                'request_id' => $request->attributes->get('request_id'),
                'asset_id' => $assetId,
                'disk' => $disk,
                'exception' => $exception::class,
            ]);
        }
    }
}
