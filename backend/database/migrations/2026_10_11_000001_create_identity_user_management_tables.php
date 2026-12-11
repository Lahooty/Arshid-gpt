<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = [
        'identity.members.create',
        'identity.roles.view',
        'identity.roles.manage',
        'identity.groups.view',
        'identity.groups.manage',
        'identity.invitations.view',
        'identity.invitations.manage',
        'identity.activity.view',
        'identity.settings.view',
        'identity.settings.manage',
    ];

    public function up(): void
    {
        Schema::create('identity_invitations', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->string('email', 254);
            $table->string('token_hash', 64)->unique();
            $table->foreignId('invited_by')->constrained('users')->restrictOnDelete();
            $table->string('status', 20)->default('pending');
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'status', 'created_at']);
            $table->index(['tenant_id', 'email']);
        });

        Schema::create('identity_activity_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100)->nullable();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('target_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_key', 120);
            $table->json('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'created_at']);
            $table->index(['tenant_id', 'event_key', 'created_at']);
        });

        Schema::create('identity_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->string('key', 100);
            $table->json('value');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'key']);
        });

        foreach (self::PERMISSIONS as $key) {
            if (DB::table('identity_permissions')->where('key', $key)->exists()) {
                continue;
            }
            $separator = strrpos($key, '.');
            DB::table('identity_permissions')->insert([
                'key' => $key, 'resource' => substr($key, 0, $separator),
                'action' => substr($key, $separator + 1), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        if (Schema::hasTable('identity_operation_permission_keys')) {
            foreach (self::PERMISSIONS as $key) {
                DB::table('identity_operation_permission_keys')->insertOrIgnore(['key' => $key]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_settings');
        Schema::dropIfExists('identity_activity_logs');
        Schema::dropIfExists('identity_invitations');
        foreach (self::PERMISSIONS as $key) {
            $id = DB::table('identity_permissions')->where('key', $key)->value('id');
            if ($id === null) {
                continue;
            }
            $referenced = DB::table('identity_role_permissions')->where('permission_id', $id)->exists()
                || DB::table('identity_user_permission_overrides')->where('permission_id', $id)->exists()
                || (Schema::hasTable('identity_responsibility_permissions')
                    && DB::table('identity_responsibility_permissions')->where('permission_id', $id)->exists());
            if (! $referenced) {
                DB::table('identity_permissions')->where('id', $id)->delete();
                if (Schema::hasTable('identity_operation_permission_keys')) {
                    DB::table('identity_operation_permission_keys')->where('key', $key)->delete();
                }
            }
        }
    }
};
