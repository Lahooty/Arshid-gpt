<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

final class UserMediaFolder extends Model
{
    use SoftDeletes;

    protected $table = 'user_media_folders';

    protected $fillable = ['tenant_id', 'owner_user_id', 'parent_id', 'name', 'slug', 'sort_order'];

    protected function casts(): array
    {
        return ['owner_user_id' => 'integer', 'sort_order' => 'integer'];
    }

    /** @param Builder<UserMediaFolder> $query
     * @return Builder<UserMediaFolder>
     */
    public function scopeForOwner(Builder $query, string $tenantId, int $ownerUserId): Builder
    {
        return $query->where('tenant_id', $tenantId)->where('owner_user_id', $ownerUserId);
    }

    /** @return BelongsTo<UserMediaFolder, UserMediaFolder> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<UserMediaFolder, UserMediaFolder> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return HasMany<UserMediaAsset, UserMediaFolder> */
    public function assets(): HasMany
    {
        return $this->hasMany(UserMediaAsset::class, 'folder_id');
    }
}
