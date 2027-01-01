<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $hostname
 * @property bool $is_primary
 * @property bool $https_only
 * @property string|null $verification_method
 * @property string|null $verification_token
 */
final class SiteDomainRecord extends Model
{
    protected $table = 'site_domains';

    protected $guarded = [];

    protected $casts = [
        'is_primary' => 'boolean',
        'https_only' => 'boolean',
    ];
}
