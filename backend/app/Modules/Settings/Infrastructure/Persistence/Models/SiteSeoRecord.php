<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $default_title
 * @property string $title_template
 * @property string $default_description
 * @property bool $indexable
 * @property bool $follow_links
 * @property string|null $canonical_base_url
 * @property string|null $social_image_url
 * @property string $twitter_card
 */
final class SiteSeoRecord extends Model
{
    protected $table = 'site_seo';

    protected $guarded = [];

    protected $casts = [
        'indexable' => 'boolean',
        'follow_links' => 'boolean',
    ];
}
