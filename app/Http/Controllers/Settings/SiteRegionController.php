<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Modules\Settings\Application\Geography\SiteRegionRepository;
use Modules\Settings\Domain\Site\SiteCountryCode;

final class SiteRegionController extends Controller
{
    public function __construct(
        private readonly SiteRegionRepository $regions,
    ) {}

    /** @return LengthAwarePaginator<int, array{code: string, name: string}> */
    public function index(Request $request): LengthAwarePaginator
    {
        $countryCode = strtoupper((string) $request->query('country_code', ''));
        $validated = validator(
            [
                'country_code' => $countryCode,
                'per_page' => $request->query('per_page', 50),
                'page' => $request->query('page', 1),
            ],
            [
                'country_code' => ['required', 'string', 'size:2', Rule::enum(SiteCountryCode::class)],
                'per_page' => ['integer', 'min:1', 'max:100'],
                'page' => ['integer', 'min:1'],
            ],
        )->validate();

        $country = SiteCountryCode::from($validated['country_code']);
        $perPage = (int) $validated['per_page'];
        $page = (int) $validated['page'];

        $items = array_map(
            static fn ($region): array => [
                'code' => $region->code,
                'name' => $region->name,
            ],
            $this->regions->forCountry($country),
        );

        return new LengthAwarePaginator(
            array_slice($items, ($page - 1) * $perPage, $perPage),
            count($items),
            $perPage,
            $page,
            ['path' => $request->url(), 'pageName' => 'page'],
        );
    }
}
