<?php

declare(strict_types="1");

namespace Modules\Settings\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

final class Holiday extends Model
{
    protected $table = 'holidays';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['date' => 'date', 'is_recurring' => 'boolean'];
    }
}
