<?php

declare(strict_types=1);

namespace App\Http\Controllers\Asset;

use App\Http\Controllers\Asset\AbstractMediaLibraryController;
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

final class MediaAdminController extends AbstractMediaLibraryController
{

    public function adminUserMediaOwners(Request $request, string $library, CurrentAccount $accounts): JsonResponse
    {
        $this->identity($request, $accounts);
        abort_unless($this->library($library) === 'user', 404);

        return $this->mediaOwners($request, 'user');
    }


    public function adminUserMediaIndex(Request $request, string $library, CurrentAccount $accounts): JsonResponse
    {
        $userId = $this->identity($request, $accounts);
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
        $this->identity($request, $accounts);
        abort_unless($this->library($library) === 'user', 404);

        $asset = UserMediaAsset::query()

            ->where('processing_status', '<>', 'transfer_pending')
            ->withTrashed()
            ->find((int) $assetId);

        if ($asset === null) {

            return $this->failure('ASSET_NOT_FOUND', 'فایل موردنظر پیدا نشد یا در دسترس نیست.', 404);
        }

        $versions = DB::table('user_media_asset_versions')

            ->where('owner_user_id', $asset->owner_user_id)
            ->where('asset_id', $asset->id)
            ->orderByDesc('version_number')
            ->get(['id', 'version_number', 'checksum_sha256', 'byte_size', 'created_at', 'deleted_at']);

        $derivatives = DB::table('user_media_derivatives')

            ->where('owner_user_id', $asset->owner_user_id)
            ->where('asset_id', $asset->id)
            ->orderBy('variant')
            ->get(['id', 'version_id', 'variant', 'mime_type', 'width', 'height', 'status', 'created_at']);

        $watermarkReferences = DB::table('user_media_watermark_presets')

            ->where('owner_user_id', $asset->owner_user_id)
            ->where('logo_asset_id', $asset->id)
            ->get(['id', 'name', 'kind', 'is_default']);

        $auditEvents = DB::table('user_media_audit_events')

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
}
