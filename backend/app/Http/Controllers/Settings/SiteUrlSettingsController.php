<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Application\Url\TenantUrlSettingsRepository;
use Modules\Settings\Domain\Site\Capability;
use Modules\Settings\Domain\Url\UrlPatternKey;
use Modules\Settings\Domain\Url\UrlSettings;

final class SiteUrlSettingsController extends Controller
{
    public function show(
        Request $request,
        CurrentAccount $accounts,
        SelectSiteType $siteTypes,
        TenantUrlSettingsRepository $urls,
    ): JsonResponse {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        $tenantId = (string) $account->tenant_id;
        $settings = $urls->get($tenantId);
        $commerce = $siteTypes->current($tenantId)?->has(Capability::COMMERCE) ?? false;

        $patterns = array_filter(
            $settings->patterns,
            static fn (string $pattern, string $key): bool => UrlPatternKey::from($key)->isCommerce() === false || $commerce,
            ARRAY_FILTER_USE_BOTH,
        );

        return response()->json([
            'homepage_path' => $settings->homepagePath,
            'patterns' => $patterns,
            'rules' => [
                'trailing_slash_policy' => $settings->trailingSlashPolicy,
                'lowercase_slugs' => $settings->lowercaseSlugs,
                'redirect_on_slug_change' => $settings->redirectOnSlugChange,
            ],
            'available_pattern_keys' => array_values(array_filter(
                array_map(static fn (UrlPatternKey $key): string => $key->value, UrlPatternKey::cases()),
                static fn (string $key): bool => $commerce || UrlPatternKey::from($key)->isCommerce() === false,
            )),
        ]);
    }

    public function update(
        Request $request,
        CurrentAccount $accounts,
        SelectSiteType $siteTypes,
        TenantUrlSettingsRepository $urls,
    ): JsonResponse {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        $validated = $request->validate([
            'homepage_path' => ['sometimes', 'string', 'max:512'],
            'patterns' => ['sometimes', 'array'],
            'patterns.*' => ['string', 'max:512'],
            'trailing_slash_policy' => ['sometimes', 'in:never,always'],
            'lowercase_slugs' => ['sometimes', 'boolean'],
            'redirect_on_slug_change' => ['sometimes', 'boolean'],
        ]);

        $tenantId = (string) $account->tenant_id;
        $current = $urls->get($tenantId);
        $attributes = array_replace($current->toArray(), array_intersect_key($validated, array_flip([
            'homepage_path', 'patterns', 'trailing_slash_policy', 'lowercase_slugs', 'redirect_on_slug_change',
        ])));

        $commerce = $siteTypes->current($tenantId)?->has(Capability::COMMERCE) ?? false;
        foreach (array_keys($validated['patterns'] ?? []) as $key) {
            $patternKey = UrlPatternKey::tryFrom((string) $key);
            abort_if($patternKey === null, 422, 'Unknown URL pattern key.');
            abort_if($patternKey->isCommerce() && $commerce === false, 422, 'Commerce URL pattern is unavailable for this site type.');
        }

        try {
            $urls->save($tenantId, UrlSettings::fromArray($attributes));
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        return $this->show($request, $accounts, $siteTypes, $urls);
    }
}
