<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property string $tenant_id
 * @property int|null $folder_id
 * @property int|null $uploaded_by_user_id
 * @property string $original_name
 * @property string $mime_type
 * @property string|null $extension
 * @property int $byte_size
 * @property int|null $width
 * @property int|null $height
 * @property string $original_path
 * @property string $processing_status
 * @property array<string, mixed>|null $metadata
 */
final class SiteMediaAsset extends Model
{
    use SoftDeletes;

    protected $table = 'site_media_assets';

    protected $fillable = [
        'tenant_id', 'folder_id', 'uploaded_by_user_id', 'original_name',
        'mime_type', 'extension', 'byte_size', 'source_byte_size', 'checksum_sha256', 'source_checksum_sha256', 'width',
        'height', 'duration_ms', 'storage_disk', 'original_path',
        'processing_status', 'upload_key', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'byte_size' => 'integer',
            'source_byte_size' => 'integer',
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

    /** @return BelongsTo<SiteMediaFolder, $this> */
    public function folder(): BelongsTo
    {
        return $this->belongsTo(SiteMediaFolder::class, 'folder_id');
    }

    /** @return HasMany<SiteMediaAssetVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(SiteMediaAssetVersion::class, 'asset_id');
    }

    /** @return HasMany<SiteMediaDerivative, $this> */
    public function derivatives(): HasMany
    {
        return $this->hasMany(SiteMediaDerivative::class, 'asset_id');
    }

    /** @return HasMany<SiteMediaUsage, $this> */
    public function usages(): HasMany
    {
        return $this->hasMany(SiteMediaUsage::class, 'asset_id');
    }
}
