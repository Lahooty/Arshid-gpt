<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

final class TenantMeasurementUnitProfile extends Model
{
    protected $table = 'tenant_measurement_unit_profiles';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'enabled_units' => 'array',
        ];
    }
}
