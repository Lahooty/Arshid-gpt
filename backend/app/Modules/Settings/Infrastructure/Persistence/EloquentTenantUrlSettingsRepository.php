<?php

declare(strict_types=1);

namespace Modules\\Settings\\Infrastructure\\Persistence;

use Modules\\Settings\\Application\\Url\\TenantUrlSettingsRepository;
use Modules\\Settings\\Domain\\Url\\UrlSettings;
use Modules\\Settings\\Infrastructure\\Persistence\\Models\\TenantUrlSetting;

final class EloquentTenantUrlSettingsRepository implements TenantUrlSettingsRepository
{
    public function get(): UrlSettings
    {
        $settings = TenantUrlSetting::query()->orderBy('id')->first() ?? new TenantUrlSetting;
        return UrlSettings::fromArray([
            'homepage_path' => $settings->homepage_path ?? '/',
            'patterns' => $settings->patterns_json,
            'trailing_slash_policy' => $settings->trailing_slash_policy,
            'lowercase_slugs' => $settings->lowercase_slugs,
            'redirect_on_slug_change' => $settings->redirect_on_slug_change,
        ]);
    }

    public function save(UrlSettings $settings): void
    {
        $data = $settings->toArray();
        $record = TenantUrlSetting::query()->orderBy('id')->first() ?? new TenantUrlSetting;
        $record->fill([
            'homepage_path' => $data['homepage_path'],
            'patterns_json' => $data['patterns'],
            'trailing_slash_policy' => $data['trailing_slash_policy'],
            'lowercase_slugs' => $data['lowercase_slugs'],
            'redirect_on_slug_change' => $data['redirect_on_slug_change'],
        ]);
        $record->save();
    }
}
