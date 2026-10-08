<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('person_identity_audits', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('person_id');
            $table->string('subject_type', 32);
            $table->uuid('subject_id');
            $table->string('action', 32);
            $table->string('actor_type', 32)->nullable();
            $table->uuid('actor_id')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at');
            $table->foreign('person_id')->references('id')->on('persons')->restrictOnDelete();
            $table->index(['person_id', 'created_at']);
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('person_identity_audits');
    }
};
