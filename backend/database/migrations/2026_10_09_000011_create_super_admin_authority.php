<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('identity_super_admins', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('previous_group_code', 4)->nullable();
            $table->foreignId('assigned_by_user_id')->constrained('users');
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('active');
            $table->timestamp('assigned_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'user_id']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('identity_authority_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('subject_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_key', 100);
            $table->json('details')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'occurred_at']);
            $table->index(['tenant_id', 'event_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_authority_audit_events');
        Schema::dropIfExists('identity_super_admins');
    }
};
