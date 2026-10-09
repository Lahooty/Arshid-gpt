<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('identity_code_catalog')->updateOrInsert(
            [
                'namespace' => 'responsibility_template',
                'code' => 'general-site-member',
            ],
            [
                'label' => 'General Site Member',
                'category' => 'responsibility_template',
                'description' => 'Minimal member access to the member’s own account profile and own order history, subject to resource-level authorization and site capabilities.',
                'status' => 'active',
                'is_system' => true,
                'is_assignable' => true,
                'metadata' => json_encode([
                    'group_code' => '1300',
                    'group_mapping' => 'mapped to group code',
                ], JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        DB::table('identity_code_catalog')
            ->where('namespace', 'responsibility_template')
            ->where('code', 'general-site-member')
            ->delete();
    }
};
