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
        Schema::create('identity_site_owner', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->timestamps();
        });
        Schema::create('identity_user_roles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('identity_roles')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'role_id']);
            $table->index('user_id');
        });
        Schema::table('identity_user_groups', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable()->after('membership_id')->constrained('users')->cascadeOnDelete();
        });
        DB::table('identity_user_groups as ug')
            ->join('identity_memberships as m', 'm.id', '=', 'ug.membership_id')
            ->select(['ug.id', 'm.user_id'])
            ->orderBy('ug.id')
            ->chunk(500, static function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('identity_user_groups')->where('id', $row->id)->update(['user_id' => $row->user_id]);
                }
            });
        Schema::create('identity_user_responsibilities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('responsibility_id')->constrained('identity_responsibilities')->cascadeOnDelete();
            $table->string('status', 20)->default('pending');
            $table->foreignId('assigned_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'responsibility_id']);
            $table->index(['user_id', 'status']);
        });
        if (Schema::hasTable('identity_membership_roles')) {
            $legacyRoles = DB::table('identity_membership_roles as mr')
                ->join('identity_memberships as m', 'm.id', '=', 'mr.membership_id')
                ->select(['m.user_id', 'mr.role_id', 'mr.created_at', 'mr.updated_at']);
            DB::table('identity_user_roles')->insertUsing(
                ['user_id', 'role_id', 'created_at', 'updated_at'],
                $legacyRoles,
            );
        }
        $legacyResponsibilities = DB::table('identity_membership_responsibilities as mr')
            ->join('identity_memberships as m', 'm.id', '=', 'mr.membership_id')
            ->select([
                'm.user_id', 'mr.responsibility_id', 'mr.status', 'mr.assigned_by_user_id',
                'mr.approved_by_user_id', 'mr.revoked_by_user_id', 'mr.assigned_at',
                'mr.approved_at', 'mr.revoked_at', 'mr.created_at', 'mr.updated_at',
            ]);
        DB::table('identity_user_responsibilities')->insertUsing(
            ['user_id', 'responsibility_id', 'status', 'assigned_by_user_id', 'approved_by_user_id',
                'revoked_by_user_id', 'assigned_at', 'approved_at', 'revoked_at', 'created_at', 'updated_at'],
            $legacyResponsibilities,
        );
        DB::table('accounts')->where('status', 'active')->whereNotNull('owner_user_id')
            ->orderBy('id')->pluck('owner_user_id')->each(static function ($userId): void {
                DB::table('identity_site_owner')->insertOrIgnore([
                    'user_id' => $userId, 'created_at' => now(), 'updated_at' => now(),
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_user_responsibilities');
        Schema::dropIfExists('identity_user_roles');
        Schema::dropIfExists('identity_site_owner');
        Schema::table('identity_user_groups', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
