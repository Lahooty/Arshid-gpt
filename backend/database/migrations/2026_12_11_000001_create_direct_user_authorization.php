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
        // Validate the legacy boundary before creating or copying anything.
        $accountCount = DB::table('accounts')->count();
        if ($accountCount > 1) {
            throw new RuntimeException(
                "Cannot convert {$accountCount} legacy accounts into one installation. "
                .'Select and reconcile the intended website before migrating; no authorization records were changed.',
            );
        }

        if ($accountCount === 1 && DB::table('accounts')->where('status', 'active')->doesntExist()) {
            throw new RuntimeException(
                'The single legacy account is not active. Verify its lifecycle state before creating an installation Owner.',
            );
        }

        if (DB::table('accounts')->where('status', 'active')->whereNull('owner_user_id')->exists()) {
            throw new RuntimeException(
                'Cannot create the installation Owner: the active legacy account has no owner_user_id. '
                .'No authorization records were changed.',
            );
        }

        $ownerCount = DB::table('accounts')->where('status', 'active')
            ->whereNotNull('owner_user_id')->distinct()->count('owner_user_id');
        if ($ownerCount > 1) {
            throw new RuntimeException(
                "Cannot create a single installation Owner: {$ownerCount} distinct active account owners exist. "
                .'Verify the intended Owner before rerunning; no records were changed.',
            );
        }

        $duplicateMembership = DB::table('identity_memberships')
            ->select('user_id')->groupBy('user_id')->havingRaw('COUNT(*) > 1')->first();
        if ($duplicateMembership !== null) {
            throw new RuntimeException(
                "Cannot migrate membership responsibilities: user {$duplicateMembership->user_id} has multiple legacy memberships. "
                .'Reconcile the membership records before rerunning; no records were changed.',
            );
        }

        $duplicateResponsibility = DB::table('identity_membership_responsibilities as mr')
            ->join('identity_memberships as m', 'm.id', '=', 'mr.membership_id')
            ->select(['m.user_id', 'mr.responsibility_id'])
            ->groupBy(['m.user_id', 'mr.responsibility_id'])
            ->havingRaw('COUNT(*) > 1')->first();
        if ($duplicateResponsibility !== null) {
            throw new RuntimeException(
                "Cannot migrate responsibility assignments: user {$duplicateResponsibility->user_id} "
                ."has multiple assignments for responsibility {$duplicateResponsibility->responsibility_id}. "
                .'No assignments were copied or deleted.',
            );
        }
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
    }
};
