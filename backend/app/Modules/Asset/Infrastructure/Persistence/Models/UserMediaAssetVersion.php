<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class UserMediaAssetVersion extends Model
{
    public $timestamps = false;

    protected $table = 'user_media_asset_versions';

    protected $fillable = ['tenant_id', 'owner_user_id', 'asset_id', 'version_number', 'storage_disk', 'original_path', 'checksum_sha256', 'byte_size', 'created_at'];

    protected function casts(): array
    {
        return ['owner_user_id' => 'integer', 'version_number' => 'integer', 'byte_size' => 'integer', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<UserMediaAsset, UserMediaAssetVersion> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(UserMediaAsset::class, 'asset_id');
    }
}
