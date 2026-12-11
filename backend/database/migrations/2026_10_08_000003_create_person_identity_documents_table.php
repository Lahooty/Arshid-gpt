<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('person_identity_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('person_id');
            $table->string('document_type', 32);
            $table->string('country_code', 2);
            $table->string('document_key', 64)->unique();
            $table->text('document_number_ciphertext');
            $table->string('status', 16)->default('unverified');
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->foreign('person_id')->references('id')->on('persons')->restrictOnDelete();
            $table->index(['person_id', 'status']);
            $table->index(['country_code', 'document_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('person_identity_documents');
    }
};
