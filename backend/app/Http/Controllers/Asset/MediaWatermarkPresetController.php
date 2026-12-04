<?php

declare(strict_types=1);

namespace App\Http\Controllers\Asset;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Identity\Application\Account\CurrentAccount;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class MediaWatermarkPresetController extends Controller
{
    public function index(Request $request, string $library, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId, $userId] = $this->identity($request, $library, $accounts);
        $query = DB::table($this->table($library))->where('tenant_id', $tenantId);
        if ($library === 'user') {
            $query->where('owner_user_id', $userId);
        }

        return response()->json(['presets' => $query->orderByDesc('is_default')->orderBy('name')->get()]);
    }

    public function store(Request $request, string $library, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId, $userId] = $this->identity($request, $library, $accounts);
        $data = $this->validated($request, $library, $tenantId, $userId);
        $table = $this->table($library);

        $id = DB::transaction(function () use ($data, $table, $library, $tenantId, $userId, $request): int {
            $this->lockLogoAsset(
                $library,
                $tenantId,
                $userId,
                isset($data['logo_asset_id']) ? (int) $data['logo_asset_id'] : null,
            );

            if ($data['is_default'] ?? false) {
                $defaults = DB::table($table)->where('tenant_id', $tenantId);
                if ($library === 'user') {
                    $defaults->where('owner_user_id', $userId);
                } else {
                    $defaults->where('folder_id', $data['folder_id'] ?? null);
                }
                $defaults->update(['is_default' => false, 'updated_at' => now()]);
            }

            $attributes = [
                'tenant_id' => $tenantId,
                'name' => $data['name'],
                'kind' => $data['kind'],
                'level' => $data['level'],
                'text' => $data['text'] ?? null,
                'logo_asset_id' => $data['logo_asset_id'] ?? null,
                'config' => json_encode($data['config'] ?? [], JSON_THROW_ON_ERROR),
                'is_default' => $data['is_default'] ?? false,
                'config_version' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if ($library === 'site') {
                $attributes['folder_id'] = $data['folder_id'] ?? null;
            } else {
                $attributes['owner_user_id'] = $userId;
            }

            $id = (int) DB::table($table)->insertGetId($attributes);
            $this->audit($library, $tenantId, $userId, 'watermark.preset.created', $id, $request);

            return $id;
        });

        return response()->json(['preset' => DB::table($table)->where('id', $id)->first()], 201);
    }

    public function update(Request $request, string $library, int $presetId, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId, $userId] = $this->identity($request, $library, $accounts);
        $table = $this->table($library);
        $query = DB::table($table)->where('tenant_id', $tenantId)->where('id', $presetId);
        if ($library === 'user') {
            $query->where('owner_user_id', $userId);
        }
        $existing = $query->first();
        if ($existing === null) {
            return response()->json(['message' => 'قالب واترمارک پیدا نشد.'], 404);
        }

        $data = $this->validated($request, $library, $tenantId, $userId, true);
        $effectiveKind = $data['kind'] ?? $existing->kind;
        $effectiveText = $data['text'] ?? $existing->text;
        $effectiveLogoId = $data['logo_asset_id'] ?? $existing->logo_asset_id;
        if ($effectiveKind === 'text' && trim((string) $effectiveText) === '') {
            abort(422, 'متن واترمارک الزامی است.');
        }
        if ($effectiveKind === 'image' && $effectiveLogoId === null) {
            abort(422, 'انتخاب لوگوی واترمارک الزامی است.');
        }
        DB::transaction(function () use ($data, $table, $library, $tenantId, $userId, $presetId, $request, $existing): void {
            $effectiveLogoId = array_key_exists('logo_asset_id', $data)
                ? $data['logo_asset_id']
                : $existing->logo_asset_id;
            $this->lockLogoAsset(
                $library,
                $tenantId,
                $userId,
                $effectiveLogoId === null ? null : (int) $effectiveLogoId,
            );

            if (($data['is_default'] ?? false) === true) {
                $defaults = DB::table($table)->where('tenant_id', $tenantId)->where('id', '<>', $presetId);
                if ($library === 'user') {
                    $defaults->where('owner_user_id', $userId);
                } else {
                    $defaults->where('folder_id', $data['folder_id'] ?? $existing->folder_id);
                }
                $defaults->update(['is_default' => false, 'updated_at' => now()]);
            }

            $updates = [];
            foreach (['name', 'kind', 'level', 'text', 'logo_asset_id', 'is_default', 'folder_id'] as $field) {
                if (array_key_exists($field, $data) && ! ($library === 'user' && $field === 'folder_id')) {
                    $updates[$field] = $data[$field];
                }
            }
            if (array_key_exists('config', $data)) {
                $updates['config'] = json_encode($data['config'], JSON_THROW_ON_ERROR);
            }
            if ($updates === []) {
                return;
            }
            $updates['config_version'] = (int) $existing->config_version + 1;
            $updates['updated_at'] = now();
            DB::table($table)->where('tenant_id', $tenantId)->where('id', $presetId)->update($updates);
            $this->audit($library, $tenantId, $userId, 'watermark.preset.updated', $presetId, $request);
        });

        return response()->json(['preset' => DB::table($table)->where('id', $presetId)->first()]);
    }

    public function preview(Request $request, string $library, CurrentAccount $accounts): SymfonyResponse
    {
        [$tenantId, $userId] = $this->identity($request, $library, $accounts);
        $data = $request->validate([
            'asset_id' => ['required', 'integer', 'min:1'],
            'kind' => ['required', 'in:text,image'],
            'level' => ['required', 'in:random,hard,light,super_light'],
            'text' => ['sometimes', 'nullable', 'string', 'max:500'],
            'logo_asset_id' => ['required_if:kind,image', 'nullable', 'integer', 'min:1'],
            'config' => ['sometimes', 'array'],
            'config.opacity' => ['sometimes', 'numeric', 'between:0.01,1'],
            'config.scale' => ['sometimes', 'numeric', 'between:0.04,0.5'],
            'config.rotation' => ['sometimes', 'numeric', 'between:-180,180'],
            'config.placement' => ['sometimes', 'in:top-left,top-right,bottom-left,bottom-right,center'],
            'config.position' => ['sometimes', 'in:top-left,top-right,bottom-left,bottom-right,center'],
            'config.font_size' => ['sometimes', 'integer', 'between:10,160'],
            'config.color' => ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        $assetQuery = DB::table($library === 'site' ? 'site_media_assets' : 'user_media_assets')
            ->where('tenant_id', $tenantId)->where('id', $data['asset_id'])->whereNull('deleted_at');
        if ($library === 'user') {
            $assetQuery->where('owner_user_id', $userId);
        }
        $asset = $assetQuery->first();
        abort_if($asset === null || ! str_starts_with((string) $asset->mime_type, 'image/'), 404, 'تصویر پیدا نشد.');

        $settingsQuery = DB::table($library === 'site' ? 'site_media_library_settings' : 'user_media_library_settings')
            ->where('tenant_id', $tenantId);
        if ($library === 'user') {
            $settingsQuery->where('owner_user_id', $userId);
        }
        $librarySettings = $settingsQuery->first();
        abort_if($librarySettings === null, 409, 'تنظیمات کتابخانه رسانه در دسترس نیست.');
        $webpQuality = (int) $librarySettings->webp_quality;

        $config = $data['config'] ?? [];
        $defaults = match ($data['level']) {
            'hard' => ['opacity' => 0.82, 'scale' => 0.32],
            'light' => ['opacity' => 0.28, 'scale' => 0.18],
            'super_light' => ['opacity' => 0.12, 'scale' => 0.09],
            default => ['opacity' => 0.35, 'scale' => 0.18],
        };
        $opacity = (float) ($config['opacity'] ?? $defaults['opacity']);
        $scale = (float) ($config['scale'] ?? $defaults['scale']);
        $rotation = (float) ($config['rotation'] ?? 0);
        $anchors = ['top-left', 'top-right', 'bottom-left', 'bottom-right', 'center'];
        $position = $data['level'] === 'random'
            ? $anchors[random_int(0, count($anchors) - 1)]
            : (string) ($config['placement'] ?? $config['position'] ?? 'bottom-right');
        $text = trim((string) ($data['text'] ?? ''));
        $logoBytes = null;

        if ($data['kind'] === 'text') {
            abort_if($text === '', 422, 'متن واترمارک الزامی است.');
        } else {
            $logoQuery = DB::table($library === 'site' ? 'site_media_assets' : 'user_media_assets')
                ->where('tenant_id', $tenantId)->where('id', $data['logo_asset_id'])->whereNull('deleted_at')
                ->where('mime_type', 'like', 'image/%');
            if ($library === 'user') {
                $logoQuery->where('owner_user_id', $userId);
            }
            $logo = $logoQuery->first();
            abort_if($logo === null, 422, 'لوگوی واترمارک در همین کتابخانه پیدا نشد.');
            $logoBytes = Storage::disk((string) $logo->storage_disk)->get((string) $logo->original_path);
            abort_unless(is_string($logoBytes) && $logoBytes !== '', 422, 'فایل لوگوی واترمارک قابل خواندن نیست.');
        }

        try {
            $image = new \Imagick;
            if (! $image->readImageBlob(Storage::disk((string) $asset->storage_disk)->get((string) $asset->original_path))) {
                throw new \DomainException('تصویر قابل خواندن نیست.');
            }
            $frames = $image->coalesceImages();
            foreach ($frames as $frame) {
                $width = $frame->getImageWidth();
                $height = $frame->getImageHeight();
                if ($data['kind'] === 'text') {
                    $draw = new \ImagickDraw;
                    $draw->setFont('DejaVu-Sans');
                    $draw->setFontSize((int) ($config['font_size'] ?? max(18, (int) ($width * $scale * 0.55))));
                    $draw->setFillColor(new \ImagickPixel((string) ($config['color'] ?? '#ffffff')));
                    $draw->setFillOpacity($opacity);
                    $metrics = $frame->queryFontMetrics($draw, $text);
                    $markWidth = (int) ceil($metrics['textWidth']);
                    $markHeight = (int) ceil($metrics['textHeight']);
                    [$x, $y] = $this->previewPosition($position, $width, $height, $markWidth, $markHeight);
                    $frame->annotateImage($draw, $x, $y + $markHeight, $rotation, $text);
                    $draw->clear();
                } else {
                    $mark = new \Imagick;
                    $mark->readImageBlob($logoBytes);
                    $mark->setImageFormat('png');
                    $mark->resizeImage(max(24, (int) ($width * $scale)), 0, \Imagick::FILTER_LANCZOS, 1);
                    $mark->evaluateImage(\Imagick::EVALUATE_MULTIPLY, $opacity, \Imagick::CHANNEL_ALPHA);
                    if ($rotation !== 0.0) {
                        $mark->rotateImage(new \ImagickPixel('transparent'), $rotation);
                    }
                    [$x, $y] = $this->previewPosition($position, $width, $height, $mark->getImageWidth(), $mark->getImageHeight());
                    $frame->compositeImage($mark, \Imagick::COMPOSITE_OVER, $x, $y);
                    $mark->clear();
                }
                $frame->setImageFormat('webp');
                $frame->setImageCompressionQuality($webpQuality);
            }

            $output = $frames->getImagesBlob();
            $frames->clear();
            $image->clear();
            abort_if($output === '' || substr($output, 0, 4) !== 'RIFF' || substr($output, 8, 4) !== 'WEBP', 422, 'پیش‌نمایش WebP معتبر تولید نشد.');

            return response($output, 200, [
                'Content-Type' => 'image/webp',
                'Cache-Control' => 'no-store, private',
                'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            ]);
        } catch (\DomainException|\ImagickException $exception) {
            if (isset($frames)) {
                $frames->clear();
            }
            if (isset($image)) {
                $image->clear();
            }

            return response()->json([
                'error' => [
                    'code' => 'MEDIA_IMAGE_PREVIEW_REJECTED',
                    'message' => 'تصویر یا محتوای آن برای ساخت پیش‌نمایش قابل پردازش نیست.',
                    'request_id' => $request->attributes->get('request_id'),
                ],
            ], 422);
        }
    }

    public function destroy(Request $request, string $library, int $presetId, CurrentAccount $accounts): JsonResponse
    {
        [$tenantId, $userId] = $this->identity($request, $library, $accounts);
        $table = $this->table($library);
        $query = DB::table($table)->where('tenant_id', $tenantId)->where('id', $presetId);
        if ($library === 'user') {
            $query->where('owner_user_id', $userId);
        }
        if ($query->first() === null) {
            return response()->json(['message' => 'قالب واترمارک پیدا نشد.'], 404);
        }

        $derivatives = DB::table($library === 'site' ? 'site_media_derivatives' : 'user_media_derivatives')
            ->where('tenant_id', $tenantId)->where('watermark_preset_key', (string) $presetId);
        if ($library === 'user') {
            $derivatives->where('owner_user_id', $userId);
        }
        if ($derivatives->exists()) {
            return response()->json(['message' => 'قالب به مشتقات موجود ارجاع دارد و قابل حذف نیست.'], 409);
        }

        DB::transaction(function () use ($query, $library, $tenantId, $userId, $presetId, $request): void {
            $query->delete();
            $this->audit($library, $tenantId, $userId, 'watermark.preset.deleted', $presetId, $request);
        });

        return response()->json(['message' => 'قالب واترمارک حذف شد.']);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, string $library, string $tenantId, int $userId, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';
        $rules = [
            'name' => [$required, 'string', 'min:2', 'max:120'],
            'kind' => [$required, 'in:text,image'],
            'level' => [$required, 'in:random,hard,light,super_light'],
            'text' => ['sometimes', 'nullable', 'string', 'max:500'],
            'logo_asset_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'config' => ['sometimes', 'array'],
            'config.opacity' => ['sometimes', 'numeric', 'between:0.01,1'],
            'config.scale' => ['sometimes', 'numeric', 'between:0.04,0.5'],
            'config.rotation' => ['sometimes', 'numeric', 'between:-180,180'],
            'config.edge_padding' => ['sometimes', 'integer', 'between:4,200'],
            'config.tile_spacing' => ['sometimes', 'integer', 'between:20,1000'],
            'config.tile' => ['sometimes', 'boolean'],
            'config.placement' => ['sometimes', 'in:top-left,top-right,bottom-left,bottom-right,center'],
            'config.position' => ['sometimes', 'in:top-left,top-right,bottom-left,bottom-right,center'],
            'config.font_size' => ['sometimes', 'integer', 'between:10,160'],
            'config.color' => ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'is_default' => ['sometimes', 'boolean'],
        ];
        if ($library === 'site') {
            $rules['folder_id'] = ['sometimes', 'nullable', 'integer', 'min:1'];
        }

        $data = $request->validate($rules);
        if (isset($data['folder_id']) && $library === 'site') {
            abort_unless(DB::table('site_media_folders')->where('id', $data['folder_id'])->where('tenant_id', $tenantId)->exists(), 404, 'پوشه پیدا نشد.');
        }
        if (isset($data['logo_asset_id'])) {
            $logo = DB::table($library === 'site' ? 'site_media_assets' : 'user_media_assets')
                ->where('id', $data['logo_asset_id'])->where('tenant_id', $tenantId)->whereNull('deleted_at');
            if ($library === 'user') {
                $logo->where('owner_user_id', $userId);
            }
            abort_unless($logo->where('mime_type', 'like', 'image/%')->exists(), 422, 'لوگوی انتخاب‌شده در همین کتابخانه موجود نیست.');
        }
        $kind = $data['kind'] ?? null;
        if (! $partial && $kind === 'text' && trim((string) ($data['text'] ?? '')) === '') {
            abort(422, 'متن واترمارک الزامی است.');
        }
        if (! $partial && $kind === 'image' && empty($data['logo_asset_id'])) {
            abort(422, 'انتخاب لوگوی واترمارک الزامی است.');
        }

        return $data;
    }

    /** @return array{0: string, 1: int} */
    private function identity(Request $request, string $library, CurrentAccount $accounts): array
    {
        // Watermark is a Site Media capability only. User Gallery may receive
        // already-watermarked bytes through transfer, but cannot create or manage marks.
        abort_unless($library === 'site', 404);
        $userId = (int) $request->user()->getAuthIdentifier();
        $account = $accounts->forUser($userId);
        abort_if($account === null, 403, 'حساب کاربری معتبر نیست.');

        return [(string) $account->tenant_id, $userId];
    }

    private function table(string $library): string
    {
        return $library === 'site' ? 'site_media_watermark_presets' : 'user_media_watermark_presets';
    }

    private function audit(string $library, string $tenantId, int $userId, string $action, int $presetId, Request $request): void
    {
        $attributes = [
            'tenant_id' => $tenantId,
            'actor_user_id' => $userId,
            'asset_id' => null,
            'action' => $action,
            'request_id' => $request->attributes->get('request_id'),
            'metadata' => json_encode(['preset_id' => $presetId], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ];
        if ($library === 'site') {
            DB::table('site_media_audit_events')->insert($attributes);
        } else {
            $attributes['owner_user_id'] = $userId;
            DB::table('user_media_audit_events')->insert($attributes);
        }
    }

    /** @return array{0:int,1:int} */
    private function previewPosition(string $position, int $width, int $height, int $markWidth, int $markHeight): array
    {
        $margin = max(4, min(200, (int) floor(min($width, $height) * 0.025)));

        return match ($position) {
            'top-left' => [$margin, $margin],
            'top-right' => [$width - $markWidth - $margin, $margin],
            'bottom-left' => [$margin, $height - $markHeight - $margin],
            'center' => [intdiv($width - $markWidth, 2), intdiv($height - $markHeight, 2)],
            default => [$width - $markWidth - $margin, $height - $markHeight - $margin],
        };
    }

    private function lockLogoAsset(string $library, string $tenantId, int $userId, ?int $assetId): void
    {
        if ($assetId === null) {
            return;
        }

        $query = DB::table($library === 'site' ? 'site_media_assets' : 'user_media_assets')
            ->where('tenant_id', $tenantId)
            ->where('id', $assetId)
            ->whereNull('deleted_at');

        if ($library === 'user') {
            $query->where('owner_user_id', $userId);
        }

        $asset = $query->lockForUpdate()->first();
        abort_if($asset === null || ! str_starts_with((string) $asset->mime_type, 'image/'), 422, 'تصویر لوگوی واترمارک در همین کتابخانه پیدا نشد.');
    }
}
