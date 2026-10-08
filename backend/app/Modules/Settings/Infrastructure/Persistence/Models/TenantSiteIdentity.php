<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

final class TenantSiteIdentity extends Model
{
    protected $table = 'tenant_site_identities';

    protected $guarded = [];
}
