<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class AccountOwnershipInvariantTest extends TestCase
{
    use RefreshDatabase;

    public function test_installation_owner_cannot_be_deleted(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Protected Owner',
            'protected-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );

        $this->expectException(QueryException::class);

        DB::table('users')->where('id', $owner->id)->delete();
    }

    public function test_owner_bootstrap_updates_the_existing_site_settings_row_without_creating_another(): void
    {
        DB::table('site_settings')->insert([
            'id' => 9,
            'country_code' => 'US',
            'timezone' => 'America/New_York',
            'calendar_system' => 'gregorian',
            'locale' => 'en',
            'week_starts_on' => 1,
            'use_24_hour_clock' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(BootstrapOwner::class)->execute(
            'Settings Owner',
            'settings-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );

        self::assertSame(1, DB::table('site_settings')->count());
        self::assertDatabaseHas('site_settings', [
            'id' => 9,
            'country_code' => 'AZ',
            'timezone' => 'UTC',
        ]);
        self::assertDatabaseMissing('site_settings', ['id' => 1]);
    }

    public function test_installation_has_exactly_one_owner_record_after_bootstrap(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Unique Owner',
            'unique-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );

        self::assertSame(1, DB::table('identity_site_owner')->count());
        self::assertSame((int) $owner->id, (int) DB::table('identity_site_owner')->value('user_id'));
    }
}
