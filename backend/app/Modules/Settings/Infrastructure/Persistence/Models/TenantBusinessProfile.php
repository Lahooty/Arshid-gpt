<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

final class TenantBusinessProfile extends Model
{
    protected $table = 'tenant_business_profiles';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'employee_count' => 'integer',
        ];
    }
}
