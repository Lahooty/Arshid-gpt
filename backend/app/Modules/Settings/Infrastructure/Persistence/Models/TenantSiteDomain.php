<?php

declare(strict_types=1);

namespace Modules\\Settings\\Infrastructure\\Persistence\\Models;

use Illuminate\\Database\\Eloquent\\Model;

final class TenantSiteDomain extends Model
{
    protected $table = 'site_domains';

    protected $guarded = [];

    protected $casts = [
        'is_primary' => 'boolean',
        'https_only' => 'boolean',
    ];
}
