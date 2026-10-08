<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Settings\Application\Site\SiteSitemapRepository;
use Modules\Settings\Domain\Site\SiteSitemap;

final class SiteSitemapController extends Controller
{
    public function show(Request $request, CurrentAccount $accounts, SiteSitemapRepository $repository): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());

        abort_if($account === null, 403, 'Account access denied.');

        return response()->json([
            'sitemap' => $repository->get((string) $account->tenant_id)->toArray(),
        ]);
    }

    public function update(Request $request, CurrentAccount $accounts, SiteSitemapRepository $repository): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());

        abort_if($account === null, 403, 'Account access denied.');

        $validated = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'include_pages' => ['sometimes', 'boolean'],
            'include_posts' => ['sometimes', 'boolean'],
            'include_products' => ['sometimes', 'boolean'],
            'include_taxonomies' => ['sometimes', 'boolean'],
            'include_media' => ['sometimes', 'boolean'],
            'max_urls_per_file' => ['sometimes', 'integer', 'min:1', 'max:50000'],
            'change_frequency' => ['sometimes', 'in:always,hourly,daily,weekly,monthly,yearly,never'],
        ]);

        $tenantId = (string) $account->tenant_id;
        $current = $repository->get($tenantId)->toArray();

        $repository->save($tenantId, new SiteSitemap(
            enabled: $validated['enabled'] ?? $current['enabled'],
            includePages: $validated['include_pages'] ?? $current['include_pages'],
            includePosts: $validated['include_posts'] ?? $current['include_posts'],
            includeProducts: $validated['include_products'] ?? $current['include_products'],
            includeTaxonomies: $validated['include_taxonomies'] ?? $current['include_taxonomies'],
            includeMedia: $validated['include_media'] ?? $current['include_media'],
            maxUrlsPerFile: $validated['max_urls_per_file'] ?? $current['max_urls_per_file'],
            changeFrequency: $validated['change_frequency'] ?? $current['change_frequency'],
        ));

        return $this->show($request, $accounts, $repository);
    }
}
