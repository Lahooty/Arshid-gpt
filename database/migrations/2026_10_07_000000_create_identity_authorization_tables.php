<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('identity_memberships', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->unique(['tenant_id', 'user_id']);
        });

        Schema::create('identity_permissions', function (Blueprint $table) {
            $table->id();
            $table->string('resource', 100);
            $table->string('action', 100);
            $table->string('key', 201)->unique();
            $table->timestamps();
        });

        Schema::create('identity_roles', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 100);
            $table->string('name', 100);
            $table->timestamps();
            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('identity_role_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id')->constrained('identity_roles')->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained('identity_permissions')->cascadeOnDelete();
            $table->string('effect', 10);
            $table->timestamps();
            $table->unique(['role_id', 'permission_id']);
        });

        Schema::create('identity_groups', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 100);
            $table->string('name', 100);
            $table->timestamps();
            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('identity_group_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained('identity_groups')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('identity_roles')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['group_id', 'role_id']);
        });

        Schema::create('identity_user_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('membership_id')->constrained('identity_memberships')->cascadeOnDelete();
            $table->foreignId('group_id')->constrained('identity_groups')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['membership_id', 'group_id']);
        });

        Schema::create('identity_user_permission_overrides', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained('identity_permissions')->cascadeOnDelete();
            $table->string('effect', 10);
            $table->timestamps();
            $table->unique(['tenant_id', 'user_id', 'permission_id']);
        });
    }

    public function down(): void
    {
        foreach ([
            'identity_user_permission_overrides',
            'identity_user_groups',
            'identity_group_roles',
            'identity_role_permissions',
            'identity_groups',
            'identity_roles',
            'identity_permissions',
            'identity_memberships',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
