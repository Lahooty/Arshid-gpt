<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence;

use Modules\Settings\Application\Localization\TenantSettingsRepository;
use Modules\Settings\Infrastructure\Persistence\Models\TenantSetting;

final class EloquentTenantSettingsRepository implements TenantSettingsRepository
{
    public function get(string $installationContext): array
    {
        $settings = TenantSetting::query()->find(1);

        return [
            'timezone' => $settings?->timezone ?? 'UTC',
            'calendar_system' => $settings?->calendar_system ?? 'gregorian',
            'locale' => $settings?->locale ?? 'en',
            'week_starts_on' => $settings?->week_starts_on ?? 1,
            'use_24_hour_clock' => $settings?->use_24_hour_clock ?? true,
            'region' => $settings?->region,
            'city' => $settings?->city,
        ];
    }

    public function update(string $installationContext, array $attributes): void
    {
        TenantSetting::query()->updateOrCreate(['id' => 1], $attributes);
    }
}
