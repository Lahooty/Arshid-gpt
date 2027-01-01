<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class SiteIdentityUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_partial_identity_updates_preserve_fields_written_by_previous_requests(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Site Identity Owner',
            'site-identity-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );

        $this->actingAs($owner)
            ->patchJson('/api/v1/settings/site/identity', ['name' => 'Arshida'])
            ->assertOk()
            ->assertJsonPath('name', 'Arshida');

        $this->patchJson('/api/v1/settings/site/identity', ['title' => 'Arshida Business OS'])
            ->assertOk()
            ->assertJsonPath('name', 'Arshida')
            ->assertJsonPath('title', 'Arshida Business OS');

        $this->getJson('/api/v1/settings/site/identity')
            ->assertOk()
            ->assertJsonPath('name', 'Arshida')
            ->assertJsonPath('title', 'Arshida Business OS');
    }

    public function test_identity_updates_reject_invalid_status_values(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Site Identity Validation Owner',
            'site-identity-validation-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );

        $this->actingAs($owner)
            ->patchJson('/api/v1/settings/site/identity', ['status' => 'offline'])
            ->assertUnprocessable();
    }
}
