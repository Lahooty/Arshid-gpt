<?php

declare(strict_types=1);

namespace App\Http\Controllers\Asset;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Account\CurrentAccount;

final class MediaLibrarySettingsController extends AbstractMediaLibraryController
{
    public function settings(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $userId = $this->identity($request, $accounts);
        $library = $this->library($request);
        $settings = $this->getOrCreateSettings($library, $userId);

        return response()->json(['settings' => $this->settingsPayload($settings)]);
    }

    public function updateSettings(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $userId = $this->identity($request, $accounts);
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
        $currentSettings = $this->getOrCreateSettings($library, $userId);
        $minPpi = (int) ($validated['min_image_ppi'] ?? $currentSettings->min_image_ppi);
        $maxPpi = (int) ($validated['max_image_ppi'] ?? $currentSettings->max_image_ppi);

        if ($minPpi > $maxPpi) {

            return $this->failure('IMAGE_PPI_POLICY_INVALID', 'حداقل PPI نمی‌تواند از حداکثر PPI بیشتر باشد.', 422);
        }
        DB::table($this->settingsTable($library))->updateOrInsert(
            $this->settingsScope($library, $userId),
            [...$validated, 'updated_at' => now()],
        );
        $this->recordAudit($library, $userId, null, null, 'media.settings.updated', $request, [
            'changed_fields' => array_keys($validated),
        ]);

        return response()->json(['message' => 'تنظیمات گالری با موفقیت ذخیره شد.', 'settings' => $this->settingsPayload($this->getOrCreateSettings($library, $userId))]);
    }

    /** @return array<string, mixed> */


    /** @return list<string> */




    /** @return array{0: float, 1: float} */


    /** @return array{0: float, 1: float} */





    /** @return EloquentBuilder<SiteMediaAsset>|EloquentBuilder<UserMediaAsset> */




    /**
     * @return array{0: string, 1: int, 2: int}
     */





    /** @return array{owner_user_id?: int} */


    /**
     * @param array{owner_user_id?: int|null, owner_name?: string|null, usage_count?: int, usage_status?: string} $ownership
     * @return array<string, mixed>
     */



    /**
     * @param array<int, SiteMediaAsset|UserMediaAsset> $assets
     * @return array<int, array{owner_user_id: int|null, owner_name: string|null, usage_count: int, usage_status: string}>
     */


    /** @param array<string, mixed> $metadata */



    /** @param array<string, mixed> $details */
}
