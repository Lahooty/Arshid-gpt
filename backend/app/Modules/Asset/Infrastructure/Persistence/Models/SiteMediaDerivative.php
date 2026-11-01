<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SiteMediaDerivative extends Model
{
    public $timestamps = false;

    protected $table = 'site_media_derivatives';

    protected $fillable = ['tenant_id', 'asset_id', 'version_id', 'variant', 'mime_type', 'width', 'height', 'storage_disk', 'storage_path', 'checksum_sha256', 'watermark_preset_key', 'status', 'created_at'];

    protected function casts(): array
    {
        return ['width' => 'integer', 'height' => 'integer', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<SiteMediaAsset, SiteMediaDerivative> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(SiteMediaAsset::class, 'asset_id');
    }

    /** @return BelongsTo<SiteMediaAssetVersion, SiteMediaDerivative> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(SiteMediaAssetVersion::class, 'version_id');
    }
}
