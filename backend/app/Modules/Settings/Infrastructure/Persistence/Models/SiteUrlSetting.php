<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $homepage_path
 * @property array<string, string> $patterns_json
 * @property string $trailing_slash_policy
 * @property bool $lowercase_slugs
 * @property bool $redirect_on_slug_change
 */
final class SiteUrlSetting extends Model
{
    protected $table = 'url_settings';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['patterns_json' => 'array', 'lowercase_slugs' => 'boolean', 'redirect_on_slug_change' => 'boolean'];
    }
}
