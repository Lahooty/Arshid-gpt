<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Settings\Application\Site\SiteSeoRepository;
use Modules\Settings\Domain\Site\SiteSeo;

final class SiteSeoController extends Controller
{
    public function __construct(
        private readonly CurrentAccount $currentAccount,
        private readonly SiteSeoRepository $repository,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $tenantId = $this->currentAccount->resolve($request->user())->tenant_id;

        return response()->json([
            'seo' => $this->repository->get($tenantId)->toArray(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'default_title' => ['sometimes', 'required', 'string', 'max:255'],
            'title_template' => ['sometimes', 'nullable', 'string', 'max:255'],
            'default_description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'indexable' => ['sometimes', 'boolean'],
            'follow_links' => ['sometimes', 'boolean'],
            'canonical_base_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'social_image_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'twitter_card' => ['sometimes', 'in:summary,summary_large_image'],
        ]);

        $tenantId = $this->currentAccount->resolve($request->user())->tenant_id;
        $current = $this->repository->get($tenantId)->toArray();

        $this->repository->save($tenantId, new SiteSeo(
            defaultTitle: $validated['default_title'] ?? $current['default_title'],
            titleTemplate: array_key_exists('title_template', $validated) ? $validated['title_template'] : $current['title_template'],
            defaultDescription: array_key_exists('default_description', $validated) ? $validated['default_description'] : $current['default_description'],
            indexable: $validated['indexable'] ?? $current['indexable'],
            followLinks: $validated['follow_links'] ?? $current['follow_links'],
            canonicalBaseUrl: array_key_exists('canonical_base_url', $validated) ? $validated['canonical_base_url'] : $current['canonical_base_url'],
            socialImageUrl: array_key_exists('social_image_url', $validated) ? $validated['social_image_url'] : $current['social_image_url'],
            twitterCard: $validated['twitter_card'] ?? $current['twitter_card'],
        ));

        return $this->show($request);
    }
}
