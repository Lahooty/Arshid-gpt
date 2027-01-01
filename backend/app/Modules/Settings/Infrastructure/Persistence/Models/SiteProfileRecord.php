<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $site_type
 * @property array<string, mixed> $capabilities
 */
final class SiteProfileRecord extends Model
{
    protected $table = 'site_profiles';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['capabilities' => 'array'];
    }
}
