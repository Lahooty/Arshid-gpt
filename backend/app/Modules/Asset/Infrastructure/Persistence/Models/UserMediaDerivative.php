<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class UserMediaDerivative extends Model
{
    public $timestamps = false;

    protected $table = 'user_media_derivatives';

    protected $fillable = ['tenant_id', 'owner_user_id', 'asset_id', 'version_id', 'variant', 'mime_type', 'width', 'height', 'storage_disk', 'storage_path', 'checksum_sha256', 'watermark_preset_key', 'status', 'created_at'];

    protected function casts(): array
    {
        return ['owner_user_id' => 'integer', 'width' => 'integer', 'height' => 'integer', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<UserMediaAsset, UserMediaDerivative> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(UserMediaAsset::class, 'asset_id');
    }

    /** @return BelongsTo<UserMediaAssetVersion, UserMediaDerivative> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(UserMediaAssetVersion::class, 'version_id');
    }
}
