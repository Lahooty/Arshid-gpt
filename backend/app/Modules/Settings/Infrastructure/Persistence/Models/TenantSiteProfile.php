<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

final class TenantSiteProfile extends Model
{
    protected $table = 'tenant_site_profiles';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'capabilities' => 'array',
        ];
    }
}
