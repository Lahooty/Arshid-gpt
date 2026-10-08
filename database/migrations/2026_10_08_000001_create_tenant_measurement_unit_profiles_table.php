<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_measurement_unit_profiles', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100)->unique();
            $table->string('country_code', 2);
            $table->string('measurement_system', 20)->default('metric');
            $table->json('enabled_units');
            $table->timestamps();

            $table->index(['tenant_id', 'country_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_measurement_unit_profiles');
    }
};
