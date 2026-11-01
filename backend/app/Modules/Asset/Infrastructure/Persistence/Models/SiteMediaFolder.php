<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

final class SiteMediaFolder extends Model
{
    use SoftDeletes;

    protected $table = 'site_media_folders';

    protected $fillable = [
        'tenant_id', 'parent_id', 'name', 'slug', 'sort_order',
        'context_type', 'context_id', 'is_system',
    ];

    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'is_system' => 'boolean'];
    }

    /** @param Builder<SiteMediaFolder> $query
     * @return Builder<SiteMediaFolder>
     */
    public function scopeForTenant(Builder $query, string $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    /** @return BelongsTo<SiteMediaFolder, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<SiteMediaFolder, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return HasMany<SiteMediaAsset, $this> */
    public function assets(): HasMany
    {
        return $this->hasMany(SiteMediaAsset::class, 'folder_id');
    }
}
