<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('identity_otp_gateways', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id', 100);
            $table->string('name', 120);
            $table->string('driver_key', 80);
            $table->string('protocol', 20);
            $table->text('endpoint')->nullable();
            $table->unsignedSmallInteger('port')->nullable();
            $table->string('username', 190)->nullable();
            $table->text('credentials_ciphertext')->nullable();
            $table->string('sender_id', 120)->nullable();
            $table->json('supported_country_codes');
            $table->boolean('sms_enabled')->default(false);
            $table->boolean('voice_enabled')->default(false);
            $table->string('sms_template', 160)->nullable();
            $table->string('voice_template', 160)->nullable();
            $table->string('status', 20)->default('draft');
            $table->timestamp('last_tested_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'name']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('identity_otp_challenges', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id', 100);
            $table->string('phone_e164', 16);
            $table->string('channel', 10);
            $table->string('code_hash', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedTinyInteger('max_attempts')->default(5);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->string('provider_reference', 190)->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'phone_e164', 'created_at'], 'identity_otp_phone_created_idx');
            $table->index(['tenant_id', 'expires_at', 'consumed_at'], 'identity_otp_expiry_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_otp_challenges');
        Schema::dropIfExists('identity_otp_gateways');
    }
};
