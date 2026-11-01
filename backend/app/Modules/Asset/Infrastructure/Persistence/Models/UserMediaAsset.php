<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

final class UserMediaAsset extends Model
{
    use SoftDeletes;

    protected $table = 'user_media_assets';

    protected $fillable = [
        'tenant_id', 'owner_user_id', 'folder_id', 'original_name',
        'mime_type', 'extension', 'byte_size', 'checksum_sha256', 'width',
        'height', 'storage_disk', 'original_path', 'processing_status',
        'upload_key', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'byte_size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'metadata' => 'array',
        ];
    }

    /** @param Builder<UserMediaAsset> $query
     * @return Builder<UserMediaAsset>
     */
    public function scopeForOwner(Builder $query, string $tenantId, int $ownerUserId): Builder
    {
        return $query->where('tenant_id', $tenantId)->where('owner_user_id', $ownerUserId);
    }

    /** @return BelongsTo<UserMediaFolder, $this> */
    public function folder(): BelongsTo
    {
        return $this->belongsTo(UserMediaFolder::class, 'folder_id');
    }

    /** @return HasMany<UserMediaAssetVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(UserMediaAssetVersion::class, 'asset_id');
    }

    /** @return HasMany<UserMediaDerivative, $this> */
    public function derivatives(): HasMany
    {
        return $this->hasMany(UserMediaDerivative::class, 'asset_id');
    }
}
