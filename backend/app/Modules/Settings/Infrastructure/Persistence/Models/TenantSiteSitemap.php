<?php

declare(strict_types=1);

namespace Modules\\Settings\\Infrastructure\\Persistence\\Models;

use Illuminate\\Database\\Eloquent\\Model;

final class TenantSiteSitemap extends Model
{
    protected $table = 'site_sitemaps';

    protected $guarded = [];

    protected $casts = [
        'enabled' => 'boolean',
        'include_pages' => 'boolean',
        'include_posts' => 'boolean',
        'include_products' => 'boolean',
        'include_taxonomies' => 'boolean',
        'include_media' => 'boolean',
        'max_urls_per_file' => 'integer',
    ];
}
