<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSIONS = [
        ['asset.library', 'view', 'asset.library.view'],
        ['asset.library', 'upload', 'asset.library.upload'],
        ['asset.library', 'update', 'asset.library.update'],
        ['asset.library', 'delete', 'asset.library.delete'],
        ['asset.library', 'restore', 'asset.library.restore'],
        ['asset.library', 'manage_folders', 'asset.folders.manage'],
        ['asset.watermark', 'view', 'asset.watermark.view'],
        ['asset.watermark', 'manage', 'asset.watermark.manage'],
        ['asset.audit', 'view', 'asset.audit.view'],
    ];

    public function up(): void
    {
        $now = now();
        foreach (self::PERMISSIONS as [$resource, $action, $key]) {
            DB::table('identity_permissions')->updateOrInsert(
                ['key' => $key],
                ['resource' => $resource, 'action' => $action, 'created_at' => $now, 'updated_at' => $now],
            );
        }
    }

    public function down(): void
    {
        DB::table('identity_permissions')->whereIn('key', array_column(self::PERMISSIONS, 2))->delete();
    }
};
