<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Persistence\Models;

use Database\Factories\UserMediaAssetFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class UserMediaAsset extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $table = 'user_media_assets';

    protected static function newFactory(): UserMediaAssetFactory
    {
        return UserMediaAssetFactory::new();
    }

    protected $fillable = [
        'tenant_id', 'owner_user_id', 'folder_id', 'original_name',
        'mime_type', 'extension', 'byte_size', 'checksum_sha256', 'width',
        'height', 'storage_disk', 'original_path', 'processing_status', 'metadata',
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

    public function scopeForOwner(Builder $query, string $tenantId, int $ownerUserId): Builder
    {
        return $query->where('tenant_id', $tenantId)->where('owner_user_id', $ownerUserId);
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(UserMediaFolder::class, 'folder_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(UserMediaAssetVersion::class, 'asset_id');
    }

    public function derivatives(): HasMany
    {
        return $this->hasMany(UserMediaDerivative::class, 'asset_id');
    }
}
