<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class SettingsSiteRegionDataTest extends TestCase
{
    public function test_region_catalog_covers_all_195_supported_countries(): void
    {
        $data = $this->regionData();

        self::assertCount(195, $data);

        foreach (array_keys($data) as $countryCode) {
            self::assertMatchesRegularExpression('/^[A-Z]{2}$/', (string) $countryCode);
        }
    }

    public function test_region_catalog_uses_iso_3166_2_subdivision_codes(): void
    {
        $data = $this->regionData();

        self::assertSame('California', $data['US']['CA']);
        self::assertSame('Tehrān', $data['IR']['07']);
        self::assertSame('Bavaria', $data['DE']['BY']);
        self::assertSame('Tokyo', $data['JP']['13']);
        self::assertSame('Baku', $data['AZ']['BA']);
    }

    public function test_region_catalog_values_are_strings(): void
    {
        $data = $this->regionData();

        foreach ($data as $regions) {
            foreach ($regions as $name) {
                self::assertIsString($name);
            }
        }
    }

    public function test_countries_without_iso_subdivision_entries_remain_supported(): void
    {
        $data = $this->regionData();

        foreach (['ME', 'RS', 'SS', 'TL', 'PS'] as $country) {
            self::assertArrayHasKey($country, $data);
            self::assertSame([], $data[$country]);
        }
    }

    /**
     * @return array<string, array<int|string, string>>
     */
    private function regionData(): array
    {
        $path = dirname(__DIR__, 2).'/database/data/site_regions.json';
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded);

        return $decoded;
    }
}
