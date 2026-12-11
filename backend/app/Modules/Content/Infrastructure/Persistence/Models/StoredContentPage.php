<?php

declare(strict_types=1);

namespace Modules\Content\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class StoredContentPage extends Model
{
    use SoftDeletes;

    protected $table = 'content_pages';

    protected $fillable = ['tenant_id', 'title', 'slug', 'blocks', 'status', 'author_user_id', 'current_owner_user_id', 'review_note', 'reviewed_by_user_id', 'reviewed_at', 'submitted_at'];

    protected function casts(): array
    {
        return ['blocks' => 'array'];
    }
}
