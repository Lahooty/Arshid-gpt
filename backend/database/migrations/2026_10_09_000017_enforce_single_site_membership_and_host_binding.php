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
        // Fail closed rather than silently deleting or reassigning existing memberships.
        if (DB::table('identity_memberships')
            ->select('user_id')
            ->groupBy('user_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists()) {
            throw new RuntimeException(
                'Single-site migration blocked: duplicate user memberships exist. Reconcile memberships before retrying.',
            );
        }

        if (DB::table('accounts')
            ->whereNotNull('owner_user_id')
            ->select('owner_user_id')
            ->groupBy('owner_user_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists()) {
            throw new RuntimeException(
                'Single-site migration blocked: a user owns multiple accounts. Reconcile account ownership before retrying.',
            );
        }

        $ownerMembershipMismatch = DB::table('accounts')
            ->join('identity_memberships', 'identity_memberships.user_id', '=', 'accounts.owner_user_id')
            ->whereRaw('CAST(accounts.tenant_id AS TEXT) <> identity_memberships.tenant_id')
            ->exists();

        if ($ownerMembershipMismatch) {
            throw new RuntimeException(
                'Single-site migration blocked: an account owner is also a member of a different account. Reconcile ownership and membership before retrying.',
            );
        }

        if (DB::table('tenant_site_domains')
            ->selectRaw("LOWER(RTRIM(hostname, '.')) AS normalized_hostname")
            ->groupByRaw("LOWER(RTRIM(hostname, '.'))")
            ->havingRaw('COUNT(*) > 1')
            ->exists()) {
            throw new RuntimeException(
                'Single-site migration blocked: duplicate hostnames exist. Reconcile domain assignments before retrying.',
            );
        }

        DB::table('tenant_site_domains')->update([
            'hostname' => DB::raw("LOWER(RTRIM(hostname, '.'))"),
        ]);

        Schema::table('identity_memberships', function (Blueprint $table): void {
            $table->unique('user_id', 'identity_memberships_user_id_unique');
        });

        Schema::table('accounts', function (Blueprint $table): void {
            $table->unique('owner_user_id', 'accounts_owner_user_id_unique');
        });

        Schema::table('tenant_site_domains', function (Blueprint $table): void {
            $table->unique('hostname', 'tenant_site_domains_hostname_unique');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_site_domains', function (Blueprint $table): void {
            $table->dropUnique('tenant_site_domains_hostname_unique');
        });

        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropUnique('accounts_owner_user_id_unique');
        });

        Schema::table('identity_memberships', function (Blueprint $table): void {
            $table->dropUnique('identity_memberships_user_id_unique');
        });
    }
};
