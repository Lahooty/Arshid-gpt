<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('identity_responsibilities', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->string('code', 64);
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->string('origin', 20)->default('custom');
            $table->string('status', 20)->default('active');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('identity_responsibility_permissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('responsibility_id')->constrained('identity_responsibilities')->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained('identity_permissions')->cascadeOnDelete();
            $table->string('effect', 10);
            $table->timestamps();
            $table->unique(['responsibility_id', 'permission_id']);
        });

        Schema::create('identity_membership_responsibilities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('membership_id')->constrained('identity_memberships')->cascadeOnDelete();
            $table->foreignId('responsibility_id')->constrained('identity_responsibilities')->cascadeOnDelete();
            $table->string('status', 20)->default('pending');
            $table->foreignId('assigned_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['membership_id', 'responsibility_id']);
            $table->index(['membership_id', 'status']);
        });

        foreach ([
            ['identity.responsibilities.view', 'identity.responsibilities', 'view'],
            ['identity.responsibilities.manage', 'identity.responsibilities', 'manage'],
            ['identity.responsibilities.assign', 'identity.responsibilities', 'assign'],
            ['identity.responsibilities.approve', 'identity.responsibilities', 'approve'],
        ] as [$key, $resource, $action]) {
            DB::table('identity_permissions')->updateOrInsert(
                ['key' => $key],
                ['resource' => $resource, 'action' => $action, 'created_at' => now(), 'updated_at' => now()],
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_membership_responsibilities');
        Schema::dropIfExists('identity_responsibility_permissions');
        Schema::dropIfExists('identity_responsibilities');

        foreach ([
            'identity.responsibilities.view',
            'identity.responsibilities.manage',
            'identity.responsibilities.assign',
            'identity.responsibilities.approve',
        ] as $key) {
            $permissionId = DB::table('identity_permissions')->where('key', $key)->value('id');
            if ($permissionId !== null) {
                DB::table('identity_user_permission_overrides')->where('permission_id', $permissionId)->delete();
                DB::table('identity_role_permissions')->where('permission_id', $permissionId)->delete();
                DB::table('identity_permissions')->where('id', $permissionId)->delete();
            }
        }
    }
};
