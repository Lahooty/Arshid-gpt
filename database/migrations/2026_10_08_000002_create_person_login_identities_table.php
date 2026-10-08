<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('person_login_identities', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('person_id');
            $table->string('identity_type', 32);
            $table->string('provider', 32)->nullable();
            $table->string('identity_key', 64)->unique();
            $table->text('identifier_ciphertext');
            $table->string('country_code', 2)->nullable();
            $table->string('status', 16)->default('unverified');
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->foreign('person_id')->references('id')->on('persons')->restrictOnDelete();
            $table->index(['person_id', 'status']);
            $table->index(['identity_type', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('person_login_identities');
    }
};
