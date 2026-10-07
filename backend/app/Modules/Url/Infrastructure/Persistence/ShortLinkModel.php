<?php

declare(strict_types=1);

namespace Modules\Url\Infrastructure\Persistence;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class ShortLinkModel extends Model
{
    use HasUuids;

    protected $table = 'short_links';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';
}
