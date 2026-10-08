<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100)->unique();
            $table->string('timezone', 64)->default('UTC');
            $table->string('calendar_system', 20)->default('gregorian');
            $table->string('locale', 20)->default('en');
            $table->unsignedTinyInteger('week_starts_on')->default(1);
            $table->boolean('use_24_hour_clock')->default(true);
            $table->string('country_code', 2)->nullable();
            $table->string('country_name')->nullable();
            $table->string('region')->nullable();
            $table->string('city')->nullable();
            $table->string('default_shipping_location_id', 100)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_settings');
    }
};
