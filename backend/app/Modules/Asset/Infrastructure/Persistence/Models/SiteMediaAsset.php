<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

final class SiteMediaAsset extends Model
{
    use SoftDeletes;

    protected $table = 'site_media_assets';

    protected $fillable = [
        'tenant_id', 'folder_id', 'uploaded_by_user_id', 'original_name',
        'mime_type', 'extension', 'byte_size', 'checksum_sha256', 'width',
        'height', 'duration_ms', 'storage_disk', 'original_path',
        'processing_status', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'byte_size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'duration_ms' => 'integer',
            'metadata' => 'array',
        ];
    }

    /** @param Builder<SiteMediaAsset> $query
     * @return Builder<SiteMediaAsset>
     */
    public function scopeForTenant(Builder $query, string $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    /** @return BelongsTo<SiteMediaFolder, SiteMediaAsset> */
    public function folder(): BelongsTo
    {
        return $this->belongsTo(SiteMediaFolder::class, 'folder_id');
    }

    /** @return HasMany<SiteMediaAssetVersion, SiteMediaAsset> */
    public function versions(): HasMany
    {
        return $this->hasMany(SiteMediaAssetVersion::class, 'asset_id');
    }

    /** @return HasMany<SiteMediaDerivative, SiteMediaAsset> */
    public function derivatives(): HasMany
    {
        return $this->hasMany(SiteMediaDerivative::class, 'asset_id');
    }

    /** @return HasMany<SiteMediaUsage, SiteMediaAsset> */
    public function usages(): HasMany
    {
        return $this->hasMany(SiteMediaUsage::class, 'asset_id');
    }
}
