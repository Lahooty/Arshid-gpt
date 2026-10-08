<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_localization_settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->string('timezone', 64)->nullable();
            $table->string('calendar_system', 20)->nullable();
            $table->string('locale', 20)->nullable();
            $table->unsignedTinyInteger('week_starts_on')->nullable();
            $table->boolean('use_24_hour_clock')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_localization_settings');
    }
};
