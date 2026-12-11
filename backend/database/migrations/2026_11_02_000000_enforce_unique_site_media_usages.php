<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('site_media_usages as duplicate')
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('site_media_usages as keeper')
                    ->whereColumn('keeper.tenant_id', 'duplicate.tenant_id')
                    ->whereColumn('keeper.asset_id', 'duplicate.asset_id')
                    ->whereColumn('keeper.content_type', 'duplicate.content_type')
                    ->whereColumn('keeper.content_id', 'duplicate.content_id')
                    ->whereColumn('keeper.usage_key', 'duplicate.usage_key')
                    ->whereColumn('keeper.id', '>', 'duplicate.id');
            })
            ->delete();

        Schema::table('site_media_usages', function (Blueprint $table): void {
            $table->unique(
                ['tenant_id', 'asset_id', 'content_type', 'content_id', 'usage_key'],
                'site_media_usage_placement_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::table('site_media_usages', function (Blueprint $table): void {
            $table->dropUnique('site_media_usage_placement_unique');
        });
    }
};
