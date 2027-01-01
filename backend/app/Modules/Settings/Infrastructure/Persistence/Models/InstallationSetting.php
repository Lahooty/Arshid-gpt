<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $timezone
 * @property string $calendar_system
 * @property string $locale
 * @property int $week_starts_on
 * @property bool $use_24_hour_clock
 * @property string|null $region
 * @property string|null $city
 */
final class InstallationSetting extends Model
{
    protected $table = 'site_settings';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['use_24_hour_clock' => 'boolean'];
    }
}
