<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Modules\Asset\Application\Services\MediaCropRatioPolicy;
use Modules\Identity\Application\Account\CurrentAccount;

final class SiteMediaProcessingSettingsController extends Controller
{
    private const TYPES = ['images', 'documents', 'videos', 'audio', 'other'];

    public function show(Request $request, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId] = $this->identity($request, $accounts);
        $library = $this->library($request);
        $table = $library === 'site' ? 'site_media_processing_settings' : 'user_media_processing_settings';
        $row = DB::table($table)->where('tenant_id', $tenantId)->first();
        $configuration = $row === null ? $this->defaults() : json_decode((string) $row->configuration, true, 512, JSON_THROW_ON_ERROR);
        $configuration = MediaCropRatioPolicy::normalizeConfiguration($configuration);
        $revision = $row === null ? 0 : (int) $row->revision;

        return response()->json([
            'data' => $configuration,
            'effective' => $this->effectiveConfiguration($configuration),
            'revision' => $revision,
            'updated_at' => $row?->updated_at,
        ]);
    }

    public function update(Request $request, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId, $userId] = $this->identity($request, $accounts);
        $library = $this->library($request);
        $table = $library === 'site' ? 'site_media_processing_settings' : 'user_media_processing_settings';
        $eventsTable = $library === 'site' ? 'site_media_processing_setting_events' : 'user_media_processing_setting_events';
        $validated = Validator::make($request->all(), [
            'revision' => ['required', 'integer', 'min:0'],
            'configuration' => ['required', 'array'],
            'configuration.version' => ['required', 'integer', 'in:1'],
            'configuration.media_types' => ['required', 'array:images,documents,videos,audio,other'],
            'configuration.media_types.*' => ['required', 'array:enabled,upload,conversion,processing,crop,error_handling'],
            'configuration.media_types.*.enabled' => ['required', 'boolean'],
            'configuration.media_types.*.upload' => ['required', 'array:enabled,mode,allowed_extensions,excluded_extensions'],
            'configuration.media_types.*.upload.enabled' => ['required', 'boolean'],
            'configuration.media_types.*.upload.mode' => ['required', 'in:allow_all,allow_selected'],
            'configuration.media_types.*.upload.allowed_extensions' => ['present', 'array', 'max:100'],
            'configuration.media_types.*.upload.allowed_extensions.*' => ['string', 'regex:/^[a-z0-9]{1,12}$/'],
            'configuration.media_types.*.upload.excluded_extensions' => ['present', 'array', 'max:100'],
            'configuration.media_types.*.upload.excluded_extensions.*' => ['string', 'regex:/^[a-z0-9]{1,12}$/'],
            'configuration.media_types.*.conversion' => ['required', 'array:enabled,mode,target_format,excluded_extensions'],
            'configuration.media_types.*.conversion.enabled' => ['required', 'boolean'],
            'configuration.media_types.*.conversion.mode' => ['required', 'in:preserve,convert'],
            'configuration.media_types.*.conversion.target_format' => ['nullable', 'string', 'max:16'],
            'configuration.media_types.*.conversion.excluded_extensions' => ['present', 'array', 'max:100'],
            'configuration.media_types.*.conversion.excluded_extensions.*' => ['string', 'regex:/^[a-z0-9]{1,12}$/'],
            'configuration.media_types.*.processing' => ['required', 'array:enabled,watermark,derivatives'],
            'configuration.media_types.*.processing.enabled' => ['required', 'boolean'],
            'configuration.media_types.*.processing.watermark' => ['required', 'array:enabled,mode'],
            'configuration.media_types.*.processing.watermark.enabled' => ['required', 'boolean'],
            'configuration.media_types.*.processing.watermark.mode' => ['required', 'in:soft,medium,hard'],
            'configuration.media_types.*.processing.derivatives' => ['required', 'array:enabled,variants'],
            'configuration.media_types.*.processing.derivatives.enabled' => ['required', 'boolean'],
            'configuration.media_types.*.processing.derivatives.variants' => ['required', 'array:product_main,full,medium,small,thumbnail_grid,thumbnail_list', 'min:1'],
            'configuration.media_types.*.processing.derivatives.variants.*' => ['required', 'array:enabled,width,height,quality'],
            'configuration.media_types.*.processing.derivatives.variants.*.enabled' => ['required', 'boolean'],
            'configuration.media_types.*.processing.derivatives.variants.*.width' => ['required', 'integer', 'min:1', 'max:12000'],
            'configuration.media_types.*.processing.derivatives.variants.*.height' => ['required', 'integer', 'min:1', 'max:12000'],
            'configuration.media_types.*.processing.derivatives.variants.*.quality' => ['nullable', 'integer', 'min:1', 'max:100'],
            'configuration.media_types.*.crop' => ['required', 'array:enabled,mode,aspect_ratio,width,height,preserve_original'],
            'configuration.media_types.*.crop.enabled' => ['required', 'boolean'],
            'configuration.media_types.*.crop.mode' => ['required', 'in:free,fixed'],
            'configuration.media_types.*.crop.aspect_ratio' => ['required', 'in:'.implode(',', MediaCropRatioPolicy::SUPPORTED)],
            'configuration.media_types.*.crop.width' => ['nullable', 'integer', 'min:1', 'max:12000'],
            'configuration.media_types.*.crop.height' => ['nullable', 'integer', 'min:1', 'max:12000'],
            'configuration.media_types.*.crop.preserve_original' => ['required', 'boolean'],
            'configuration.media_types.*.error_handling' => ['required', 'array:enabled,failure_action,retry_count'],
            'configuration.media_types.*.error_handling.enabled' => ['required', 'boolean'],
            'configuration.media_types.*.error_handling.failure_action' => ['required', 'in:keep_original,reject_upload'],
            'configuration.media_types.*.error_handling.retry_count' => ['required', 'integer', 'min:0', 'max:5'],
        ])->validate();

        $configuration = $validated['configuration'];
        foreach (self::TYPES as $type) {
            if (! isset($configuration['media_types'][$type])) {
                return response()->json(['message' => 'ساختار همه تب‌های رسانه باید ارسال شود.'], 422);
            }
        }
        $conversionTargets = [
            'images' => ['webp'],
            'documents' => ['pdf'],
            'videos' => ['mp4', 'webm'],
            'audio' => ['mp3', 'ogg', 'wav'],
            'other' => [],
        ];
        foreach ($conversionTargets as $mediaType => $allowedTargets) {
            $conversion = $configuration['media_types'][$mediaType]['conversion'];
            if ($conversion['enabled'] && $conversion['mode'] === 'convert'
                && ! in_array($conversion['target_format'], $allowedTargets, true)) {
                return response()->json([
                    'message' => 'فرمت خروجی انتخاب‌شده برای این گروه رسانه‌ای پشتیبانی نمی‌شود.',
                    'media_type' => $mediaType,
                    'allowed_targets' => $allowedTargets,
                ], 422);
            }
        }
        if (strlen(json_encode($configuration, JSON_THROW_ON_ERROR)) > 65536) {
            return response()->json(['message' => 'حجم تنظیمات رسانه بیش از حد مجاز است.'], 422);
        }

        $result = DB::transaction(function () use ($tenantId, $userId, $validated, $configuration, $request, $table, $eventsTable): array {
            $settingsQuery = DB::table($table)->where('tenant_id', $tenantId);
            $row = (clone $settingsQuery)->lockForUpdate()->first();
            if ($row === null) {
                $now = now();
                DB::table($table)->insertOrIgnore([
                    'tenant_id' => $tenantId,
                    'configuration' => json_encode($configuration, JSON_THROW_ON_ERROR),
                    'revision' => 0,
                    'updated_by_user_id' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $row = (clone $settingsQuery)->lockForUpdate()->first();
            }
            if ($row === null) {
                throw new \RuntimeException('Media settings row could not be initialized.');
            }

            $currentRevision = (int) $row->revision;
            if ($currentRevision !== (int) $validated['revision']) {
                return ['conflict' => true, 'revision' => $currentRevision];
            }

            $before = $currentRevision === 0 ? null : json_decode((string) $row->configuration, true, 512, JSON_THROW_ON_ERROR);
            $nextRevision = $currentRevision + 1;
            $now = now();
            DB::table($table)->where('tenant_id', $tenantId)->update([
                'configuration' => json_encode($configuration, JSON_THROW_ON_ERROR),
                'revision' => $nextRevision,
                'updated_by_user_id' => $userId,
                'updated_at' => $now,
            ]);
            DB::table($eventsTable)->insert([
                'tenant_id' => $tenantId,
                'actor_user_id' => $userId,
                'revision' => $nextRevision,
                'before_configuration' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
                'after_configuration' => json_encode($configuration, JSON_THROW_ON_ERROR),
                'request_id' => $request->attributes->get('request_id'),
                'created_at' => $now,
            ]);

            return ['conflict' => false, 'revision' => $nextRevision];
        });

        if ($result['conflict']) {
            return response()->json([
                'error' => ['code' => 'MEDIA_SETTINGS_CONFLICT', 'message' => 'تنظیمات رسانه توسط کاربر دیگری تغییر کرده است. ابتدا نسخه جدید را دریافت کنید.'],
                'revision' => $result['revision'],
            ], 409);
        }

        return response()->json([
            'message' => 'تنظیمات رسانه ذخیره شد.',
            'revision' => $result['revision'],
            'effective' => $this->effectiveConfiguration($configuration),
        ]);
    }

    private function library(Request $request): string
    {
        $library = (string) $request->route('library', $request->query('library', 'site'));
        abort_unless(in_array($library, ['site', 'user'], true), 404);

        return $library;
    }

    /** @return array{0: string, 1: int} */
    private function identity(Request $request, CurrentAccount $accounts): array
    {
        $userId = (int) $request->user()->getAuthIdentifier();
        $account = $accounts->forUser($userId);
        abort_if($account === null, 403, 'حساب کاربری به فضای کاری معتبری متصل نیست.');

        return [(string) $account->tenant_id, $userId];
    }

    /**
     * @param array<string, mixed> $configuration
     * @return array<string, mixed>
     */
    private function effectiveConfiguration(array $configuration): array
    {
        foreach ($configuration['media_types'] ?? [] as $type => $settings) {
            $configuration['media_types'][$type] = $this->gateNode($settings, true);
        }

        return $configuration;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private function gateNode(array $node, bool $parentEnabled): array
    {
        $effectiveEnabled = $parentEnabled && (($node['enabled'] ?? true) === true);
        if (array_key_exists('enabled', $node)) {
            $node['effective_enabled'] = $effectiveEnabled;
        }
        foreach ($node as $key => $value) {
            if (is_array($value) && ! array_is_list($value)) {
                $node[$key] = $this->gateNode($value, $effectiveEnabled);
            }
        }

        return $node;
    }

    /** @return array<string, mixed> */
    private function defaults(): array
    {
        $type = static fn (bool $crop = false): array => [
            'enabled' => true,
            'upload' => ['enabled' => true, 'mode' => 'allow_all', 'allowed_extensions' => [], 'excluded_extensions' => []],
            'conversion' => ['enabled' => false, 'mode' => 'preserve', 'target_format' => null, 'excluded_extensions' => []],
            'processing' => [
                'enabled' => true,
                'watermark' => ['enabled' => false, 'mode' => 'soft'],
                'derivatives' => ['enabled' => $crop, 'variants' => [
                    'product_main' => ['enabled' => true, 'width' => 1200, 'height' => 1200, 'quality' => 88],
                    'full' => ['enabled' => true, 'width' => 2400, 'height' => 2400, 'quality' => 88],
                    'medium' => ['enabled' => true, 'width' => 960, 'height' => 960, 'quality' => 82],
                    'small' => ['enabled' => true, 'width' => 480, 'height' => 480, 'quality' => 78],
                    'thumbnail_grid' => ['enabled' => true, 'width' => 320, 'height' => 320],
                    'thumbnail_list' => ['enabled' => true, 'width' => 96, 'height' => 96],
                ]],
            ],
            'crop' => ['enabled' => $crop, 'mode' => 'free', 'aspect_ratio' => 'original', 'width' => null, 'height' => null, 'preserve_original' => true],
            'error_handling' => ['enabled' => true, 'failure_action' => 'keep_original', 'retry_count' => 1],
        ];

        $images = $type(true);
        $images['upload']['excluded_extensions'] = ['svg'];
        $images['conversion'] = ['enabled' => true, 'mode' => 'convert', 'target_format' => 'webp', 'excluded_extensions' => ['svg']];

        return [
            'version' => 1,
            'media_types' => [
                'images' => $images,
                'documents' => $type(),
                'videos' => $type(true),
                'audio' => $type(),
                'other' => $type(),
            ],
        ];
    }
}
