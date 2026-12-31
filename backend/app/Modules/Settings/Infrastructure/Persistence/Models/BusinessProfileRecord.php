<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

final class BusinessProfileRecord extends Model
{
    protected $table = 'business_profiles';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['employee_count' => 'integer'];
    }
}
