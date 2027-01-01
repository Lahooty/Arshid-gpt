<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class SingleAccountIdentityInvariantTest extends TestCase
{
    use RefreshDatabase;

    public function test_bootstrap_registers_the_owner_directly_without_account_or_membership_rows(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Single Installation Owner',
            'single-installation-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );

        self::assertSame(1, DB::table('identity_site_owner')->count());
        self::assertSame((int) $owner->id, (int) DB::table('identity_site_owner')->value('user_id'));
        self::assertSame(0, DB::table('accounts')->count());
        self::assertFalse(Schema::hasTable('identity_memberships'));

        $installation = app(CurrentAccount::class)->forUser((int) $owner->id);
        self::assertNotNull($installation);
        self::assertSame((int) $owner->id, $installation->owner_user_id);
        self::assertSame('primary', $installation->tenant_id);
    }

    public function test_a_second_owner_cannot_be_bootstrapped_for_the_same_installation(): void
    {
        app(BootstrapOwner::class)->execute(
            'Primary Owner',
            'primary-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );

        try {
            app(BootstrapOwner::class)->execute(
                'Second Owner',
                'second-owner@example.test',
                'password',
                SiteCountryCode::AZ,
            );
            self::fail('A second Owner must not be created for the same installation.');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->getStatusCode());
        }

        self::assertSame(1, DB::table('identity_site_owner')->count());
    }

    public function test_database_rejects_a_second_installation_owner_record(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Unique Owner',
            'unique-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $other = User::factory()->create();

        $this->expectException(QueryException::class);

        DB::table('identity_site_owner')->insert([
            'site_key' => 'primary',
            'user_id' => $other->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_current_installation_is_resolved_from_owner_record_and_requires_active_user(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Resolver Owner',
            'resolver-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $resolver = app(CurrentAccount::class);

        self::assertSame((int) $owner->id, $resolver->forUser((int) $owner->id)?->owner_user_id);

        DB::table('users')->where('id', $owner->id)->update(['status' => 'suspended']);
        self::assertNull($resolver->forUser((int) $owner->id));
    }
}
