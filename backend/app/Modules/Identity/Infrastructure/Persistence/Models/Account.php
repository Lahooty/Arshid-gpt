<?php

declare(strict_types=1);

namespace Modules\Identity\Infrastructure\Persistence\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class Account extends Model
{
    protected $table = 'accounts';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'string',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }
}
