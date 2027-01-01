<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property bool $enabled
 * @property bool $include_pages
 * @property bool $include_posts
 * @property bool $include_products
 * @property bool $include_taxonomies
 * @property bool $include_media
 * @property int $max_urls_per_file
 * @property string $change_frequency
 */
final class SiteSitemapRecord extends Model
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
