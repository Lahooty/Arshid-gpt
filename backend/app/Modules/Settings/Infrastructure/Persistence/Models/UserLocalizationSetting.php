<?php

declare(strict_types="1");

namespace Modules\Settings\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

final class UserLocalizationSetting extends Model
{
    protected $table = 'user_localization_settings';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['use_24_hour_clock' => 'boolean'];
    }
}
