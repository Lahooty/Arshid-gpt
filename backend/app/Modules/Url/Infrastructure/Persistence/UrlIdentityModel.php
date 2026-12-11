<?php

declare(strict_types=1);

namespace Modules\Url\Infrastructure\Persistence;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class UrlIdentityModel extends Model
{
    use HasUuids;

    protected $table = 'url_identities';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'is_indexable' => 'boolean',
            'last_modified_at' => 'immutable_datetime',
            'schema_json' => 'array',
            'components_json' => 'array',
        ];
    }
}
