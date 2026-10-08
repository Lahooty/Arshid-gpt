<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence;

use Modules\Settings\Application\Url\TenantUrlSettingsRepository;
use Modules\Settings\Domain\Url\UrlSettings;
use Modules\Settings\Infrastructure\Persistence\Models\TenantUrlSetting;

final class EloquentTenantUrlSettingsRepository implements TenantUrlSettingsRepository
{
    public function get(string $tenantId): UrlSettings
    {
        $settings = TenantUrlSetting::query()->where('tenant_id', $tenantId)->first() ?? new TenantUrlSetting();

        return UrlSettings::fromArray([
            'homepage_path' => $settings->homepage_path ?? '/',
            'patterns' => $settings?->patterns_json ?? [],
            'trailing_slash_policy' => $settings?->trailing_slash_policy ?? 'never',
            'lowercase_slugs' => $settings?->lowercase_slugs ?? true,
            'redirect_on_slug_change' => $settings?->redirect_on_slug_change ?? true,
        ]);
    }

    public function save(string $tenantId, UrlSettings $settings): void
    {
        $data = $settings->toArray();
        TenantUrlSetting::query()->updateOrCreate(
            ['tenant_id' => $tenantId],
            [
                'homepage_path' => $data['homepage_path'],
                'patterns_json' => $data['patterns'],
                'trailing_slash_policy' => $data['trailing_slash_policy'],
                'lowercase_slugs' => $data['lowercase_slugs'],
                'redirect_on_slug_change' => $data['redirect_on_slug_change'],
            ],
        );
    }
}
