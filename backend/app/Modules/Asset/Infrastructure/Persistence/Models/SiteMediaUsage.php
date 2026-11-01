<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SiteMediaUsage extends Model
{
    protected $table = 'site_media_usages';

    protected $fillable = ['tenant_id', 'asset_id', 'content_type', 'content_id', 'usage_key', 'alt_override', 'alt_override_set'];

    protected function casts(): array
    {
        return ['alt_override_set' => 'boolean'];
    }

    /** @return BelongsTo<SiteMediaAsset, SiteMediaUsage> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(SiteMediaAsset::class, 'asset_id');
    }
}
