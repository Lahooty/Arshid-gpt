<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $name
 * @property string $title
 * @property string|null $tagline
 * @property string|null $description
 * @property string|null $logo_url
 * @property string|null $favicon_url
 * @property string|null $contact_email
 * @property string|null $contact_phone
 * @property string|null $address
 * @property string $status
 * @property string|null $maintenance_message
 */
final class SiteIdentityRecord extends Model
{
    protected $table = 'site_identities';

    protected $guarded = [];
}
