<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Support\\Facades\\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('identity_permissions')->updateOrInsert(
            ['key' => 'user_media.assets.view_all'],
            [
                'resource' => 'user_media.assets',
                'action' => 'view_all',
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        DB::table('identity_permissions')->where('key', 'user_media.assets.view_all')->delete();
    }
};
