<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class SettingsSiteRegionsApiTest extends TestCase
{
    public function test_regions_are_scoped_to_the_requested_country_and_paginated(): void
    {
        $response = $this->getJson('/api/v1/regions?country_code=IR&per_page=2');

        $response
            ->assertOk()
            ->assertJsonStructure([
                'current_page',
                'per_page',
                'total',
                'last_page',
                'data' => [['code', 'name']],
            ])
            ->assertJsonPath('per_page', 2);

        $iran = $this->regionCatalog()['IR'];

        foreach ($response->json('data') as $region) {
            self::assertSame($iran[$region['code']], $region['name']);
        }

        self::assertGreaterThan(2, $response->json('total'));
    }

    public function test_region_endpoint_requires_a_country(): void
    {
        $this->getJson('/api/v1/regions')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    public function test_region_endpoint_rejects_unknown_countries(): void
    {
        $this->getJson('/api/v1/regions?country_code=ZZ')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    public function test_region_endpoint_caps_page_size_to_prevent_large_responses(): void
    {
        $this->getJson('/api/v1/regions?country_code=US&per_page=101')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function regionCatalog(): array
    {
        $path = dirname(__DIR__, 2).'/database/data/site_regions.json';
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded);

        return $decoded;
    }
}
