<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use RuntimeException;
use Tests\TestCase;

final class SingleAccountIdentityInvariantTest extends TestCase
{
    use RefreshDatabase;

    public function test_bootstrap_creates_exactly_one_identity_account_and_membership(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Single Account Owner',
            'single-account-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );

        self::assertSame(1, DB::table('users')->where('id', $owner->id)->count());
        self::assertSame(1, DB::table('accounts')->where('owner_user_id', $owner->id)->count());
        self::assertSame(1, DB::table('identity_memberships')->where('user_id', $owner->id)->count());
        self::assertNotNull(app(CurrentAccount::class)->forUser((int) $owner->id));
    }

    public function test_database_rejects_a_second_account_membership_for_the_same_identity(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Unique Membership Owner',
            'unique-membership-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );

        $this->expectException(QueryException::class);

        DB::table('identity_memberships')->insert([
            'tenant_id' => (string) Str::uuid(),
            'user_id' => $owner->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_current_account_fails_closed_when_membership_is_missing_or_ambiguous(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Account Resolution Owner',
            'account-resolution-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $resolver = app(CurrentAccount::class);

        self::assertNotNull($resolver->forUser((int) $owner->id));

        DB::table('identity_memberships')->where('user_id', $owner->id)->delete();
        self::assertNull($resolver->forUser((int) $owner->id));

        DB::table('identity_memberships')->insert([
            'tenant_id' => (string) Str::uuid(),
            'user_id' => $owner->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('identity_memberships')->insert([
            'tenant_id' => (string) Str::uuid(),
            'user_id' => $owner->id,
            'status' => 'inactive',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::table('identity_memberships', function ($table): void {
            $table->dropUnique('identity_memberships_user_id_unique');
        });

        self::assertNull($resolver->forUser((int) $owner->id));
    }

    public function test_single_account_migration_refuses_legacy_duplicates_without_deleting_them(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Legacy Duplicate Owner',
            'legacy-duplicate-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );

        Schema::table('identity_memberships', function ($table): void {
            $table->dropUnique('identity_memberships_user_id_unique');
        });

        DB::table('identity_memberships')->insert([
            'tenant_id' => (string) Str::uuid(),
            'user_id' => $owner->id,
            'status' => 'inactive',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_10_09_000009_enforce_single_account_per_identity.php');

        try {
            $migration->up();
            self::fail('The migration must reject pre-existing duplicate membership rows.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('duplicate membership rows exist', $exception->getMessage());
        }

        self::assertSame(2, DB::table('identity_memberships')->where('user_id', $owner->id)->count());
    }
}
