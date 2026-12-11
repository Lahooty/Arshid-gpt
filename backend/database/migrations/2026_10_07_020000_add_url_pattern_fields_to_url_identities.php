<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('url_identities', function (Blueprint $table): void {
            $table->string('url_pattern', 512)
                ->default('/{content_type}/{slug}/{public_id}')
                ->after('canonical_path');
            $table->json('components_json')
                ->nullable()
                ->after('url_pattern');
        });
    }

    public function down(): void
    {
        Schema::table('url_identities', function (Blueprint $table): void {
            $table->dropColumn(['url_pattern', 'components_json']);
        });
    }
};
