<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $country_code
 */
final class SiteCountryRecord extends Model
{
    protected $table = 'site_countries';

    protected $guarded = [];
}
