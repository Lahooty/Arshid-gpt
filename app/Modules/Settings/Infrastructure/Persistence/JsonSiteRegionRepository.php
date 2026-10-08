<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence;

use Illuminate\Support\Facades\Cache;
use Modules\Settings\Application\Geography\SiteRegionRepository;
use Modules\Settings\Domain\Geography\SiteRegion;
use Modules\Settings\Domain\Site\SiteCountryCode;
use RuntimeException;

final class JsonSiteRegionRepository implements SiteRegionRepository
{
    /** @return list<SiteRegion> */
    public function forCountry(SiteCountryCode $countryCode): array
    {
        $code = $countryCode->value;

        /** @var list<SiteRegion> $regions */
        $regions = Cache::remember(
            "settings.site_regions.{$code}",
            now()->addDay(),
            function () use ($code): array {
                $path = dirname(base_path()).'/database/data/site_regions.json';
                $contents = file_get_contents($path);

                if ($contents === false) {
                    throw new RuntimeException('The site region catalog could not be read.');
                }

                $catalog = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
                $countryRegions = $catalog[$code] ?? [];

                return array_map(
                    static fn (string $name, string|int $regionCode): SiteRegion => new SiteRegion(
                        (string) $regionCode,
                        $name,
                        SiteCountryCode::from($code),
                    ),
                    $countryRegions,
                    array_keys($countryRegions),
                );
            },
        );

        return $regions;
    }
}
