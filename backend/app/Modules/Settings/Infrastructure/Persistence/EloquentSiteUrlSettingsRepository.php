<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence;

use Modules\Settings\Application\Url\SiteUrlSettingsRepository;
use Modules\Settings\Domain\Url\UrlSettings;
use Modules\Settings\Infrastructure\Persistence\Models\SiteUrlSetting;

final class EloquentSiteUrlSettingsRepository implements SiteUrlSettingsRepository
{
    public function get(): UrlSettings
    {
        $settings = SiteUrlSetting::query()->orderBy('id')->first() ?? new SiteUrlSetting;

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
        $record = SiteUrlSetting::query()->orderBy('id')->first() ?? new SiteUrlSetting;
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
