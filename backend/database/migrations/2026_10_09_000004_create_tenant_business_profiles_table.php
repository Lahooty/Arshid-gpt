<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_business_profiles', function (Blueprint $table): void {
            $table->id();
            $table->uuid('tenant_id')->unique();
            $table->string('entity_type', 20);
            $table->string('name', 255);
            $table->string('registration_number', 100)->nullable();
            $table->string('national_id', 100)->nullable();
            $table->string('contact_name', 255)->nullable();
            $table->text('address');
            $table->string('phone', 50);
            $table->string('landline', 50)->nullable();
            $table->string('email', 255)->nullable();
            $table->unsignedInteger('employee_count')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'entity_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_business_profiles');
    }
};
