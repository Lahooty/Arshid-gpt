<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class AccountOwnershipInvariantTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_owner_cannot_be_cleared(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Invariant Owner',
            'account-owner-invariant@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $tenantId = DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');

        $this->expectException(QueryException::class);

        DB::table('accounts')->where('tenant_id', $tenantId)->update(['owner_user_id' => null]);
    }

    public function test_account_owner_reference_cannot_be_changed(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Immutable Owner',
            'account-owner-immutable@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $replacement = User::factory()->create(['email' => 'replacement-owner@example.test']);
        $tenantId = DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');

        $this->expectException(QueryException::class);

        DB::table('accounts')->where('tenant_id', $tenantId)->update(['owner_user_id' => $replacement->id]);
    }

    public function test_account_owner_user_cannot_be_deleted_while_the_account_exists(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Protected Owner',
            'account-owner-delete@example.test',
            'password',
            SiteCountryCode::AZ,
        );

        $this->expectException(QueryException::class);

        DB::table('users')->where('id', $owner->id)->delete();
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
        } catch (\\Symfony\\Component\\HttpKernel\\Exception\\HttpException $exception) {
            self::assertSame(409, $exception->getStatusCode());
        }

        self::assertSame(1, DB::table('identity_site_owner')->count());
        self::assertSame(1, DB::table('accounts')->count());
    }

}
