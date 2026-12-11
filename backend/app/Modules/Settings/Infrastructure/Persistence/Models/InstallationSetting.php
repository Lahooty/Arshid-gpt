<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

final class InstallationSetting extends Model
{
    protected $table = 'site_settings';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['use_24_hour_clock' => 'boolean'];
    }
}
