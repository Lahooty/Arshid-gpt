<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_site_profiles', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100)->unique();
            $table->string('site_type', 30);
            $table->json('capabilities');
            $table->timestamps();

            $table->index(['tenant_id', 'site_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_site_profiles');
    }
};
