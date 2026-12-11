<?php

declare(strict_types=1);

namespace Modules\\Settings\\Infrastructure\\Persistence\\Models;

use Illuminate\\Database\\Eloquent\\Model;

final class TenantSiteSeo extends Model
{
    protected $table = 'site_seo';

    protected $guarded = [];

    protected $casts = [
        'indexable' => 'boolean',
        'follow_links' => 'boolean',
    ];
}
