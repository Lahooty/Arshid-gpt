<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

final class BusinessHour extends Model
{
    protected $table = 'business_hours';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_closed' => 'boolean'];
    }
}
