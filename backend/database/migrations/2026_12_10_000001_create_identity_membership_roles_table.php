<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('identity_membership_roles', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('membership_id')->constrained('identity_memberships')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('identity_roles')->restrictOnDelete();
            $table->timestamps();
            $table->unique('membership_id');
            $table->index(['tenant_id', 'role_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_membership_roles');
    }
};
