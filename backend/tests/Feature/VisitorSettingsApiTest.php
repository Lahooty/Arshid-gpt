<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class VisitorSettingsApiTest extends TestCase
{
    public function test_visitor_settings_are_available_before_authentication(): void
    {
        $response = $this->getJson('/api/v1/visitor/settings', [
            'Accept-Language' => 'ru-RU,ru;q=0.9,en;q=0.8',
            'X-Timezone' => 'Europe/Moscow',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('data.effective.locale', 'ru')
            ->assertJsonPath('data.effective.country_code', 'RU')
            ->assertJsonPath('data.effective.timezone', 'Europe/Moscow')
            ->assertJsonPath('data.effective.calendar_system', 'gregorian')
            ->assertJsonPath('data.effective.measurement_system', 'metric');
    }

    public function test_visitor_can_choose_settings_without_an_account(): void
    {
        $response = $this->postJson('/api/v1/visitor/settings', [
            'locale' => 'fa-IR',
            'timezone' => 'Asia/Tehran',
            'calendar_system' => 'persian',
            'week_starts_on' => 6,
            'use_24_hour_clock' => true,
            'measurement_system' => 'metric',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('saved.0', 'locale');

        $this->assertNotNull($response->getCookie('arshida_visitor_locale'));
        $this->assertNotNull($response->getCookie('arshida_visitor_timezone'));
        $this->assertNotNull($response->getCookie('arshida_visitor_calendar'));
    }

    public function test_visitor_settings_reject_invalid_timezone(): void
    {
        $this->postJson('/api/v1/visitor/settings', [
            'timezone' => 'Mars/Olympus',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }
}
