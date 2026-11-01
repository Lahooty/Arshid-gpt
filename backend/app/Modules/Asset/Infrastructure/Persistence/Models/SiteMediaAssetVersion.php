<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SiteMediaAssetVersion extends Model
{
    public $timestamps = false;

    protected $table = 'site_media_asset_versions';

    protected $fillable = ['tenant_id', 'asset_id', 'version_number', 'storage_disk', 'original_path', 'checksum_sha256', 'byte_size', 'created_by_user_id', 'created_at'];

    protected function casts(): array
    {
        return ['version_number' => 'integer', 'byte_size' => 'integer', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<SiteMediaAsset, SiteMediaAssetVersion> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(SiteMediaAsset::class, 'asset_id');
    }
}
