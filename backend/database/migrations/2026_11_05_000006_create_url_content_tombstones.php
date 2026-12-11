<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('url_content_tombstones', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64);
            $table->string('content_type', 80);
            $table->string('content_id', 120);
            $table->timestampTz('deleted_at');
            $table->timestampsTz();
            $table->unique(['tenant_id', 'content_type', 'content_id'], 'url_content_tombstones_identity_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('url_content_tombstones');
    }
};
