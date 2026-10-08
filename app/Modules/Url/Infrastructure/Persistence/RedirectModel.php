<?php

declare(strict_types=1);

namespace Modules\Url\Infrastructure\Persistence;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class RedirectModel extends Model
{
    use HasUuids;

    protected $table = 'url_redirects';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';
}
