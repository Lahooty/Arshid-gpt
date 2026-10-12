<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Persistence\Eloquent;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class MediaFolderModel extends Model
{
    use SoftDeletes;

    protected $table = 'media_folders';

    protected $guarded = ['id', 'tenant_id', 'library_type', 'owner_user_id'];

    public function scopeForLibrary(Builder $query, string $tenantId, string $libraryType, ?int $ownerUserId): Builder
    {
        $query->where('tenant_id', $tenantId)->where('library_type', $libraryType);

        return $libraryType === 'user'
            ? $query->where('owner_user_id', $ownerUserId)
            : $query->whereNull('owner_user_id');
    }
}
