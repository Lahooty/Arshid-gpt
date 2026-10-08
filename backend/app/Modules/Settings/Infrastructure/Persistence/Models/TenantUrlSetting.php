<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

final class TenantUrlSetting extends Model
{
    protected $table = 'tenant_url_settings';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'patterns_json' => 'array',
            'lowercase_slugs' => 'boolean',
            'redirect_on_slug_change' => 'boolean',
        ];
    }
}

