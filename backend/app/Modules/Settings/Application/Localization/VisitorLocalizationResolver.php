<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Localization;

use Illuminate\Http\Request;
use Modules\Settings\Domain\Calendar\CalendarSystem;
use Modules\Settings\Domain\Measurement\MeasurementUnitDefaults;

final class VisitorLocalizationResolver
{
    private const SUPPORTED_LOCALES = [
        'en', 'fa', 'ru', 'ar', 'hy', 'tr', 'de', 'fr', 'es', 'pt', 'zh', 'ja', 'ko',
    ];

    /** @return array<string, mixed> */
    public function resolve(Request $request): array
    {
        $acceptLanguage = $request->header('Accept-Language', '');
        $locale = $this->cookieOrDetectedLocale($request, $acceptLanguage);
        $timezone = $this->cookieOrHeaderTimezone($request);
        $region = $this->regionFromLocale($acceptLanguage, $locale);
        $calendar = $this->cookieOrDefault($request, 'arshida_visitor_calendar')
            ?? ($locale === 'fa' ? CalendarSystem::Persian->value : CalendarSystem::Gregorian->value);
        $weekStartsOn = (int) ($this->cookieOrDefault($request, 'arshida_visitor_week_start')
            ?? ($locale === 'fa' || $locale === 'ar' ? 6 : 1));
        $use24HourClock = $this->cookieOrDefault($request, 'arshida_visitor_24h');
        $use24HourClock = $use24HourClock === null
            ? ! ($locale === 'en' && $region === 'US')
            : filter_var($use24HourClock, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
        $measurementSystem = $this->cookieOrDefault($request, 'arshida_visitor_measurement')
            ?? MeasurementUnitDefaults::systemForCountry($region ?? 'ZZ')->value;

        return [
            'source' => [
                'locale' => $this->cookieOrDetectedLocale($request, $acceptLanguage) === $locale ? 'cookie_or_accept_language' : 'default',
                'timezone' => $request->cookie('arshida_visitor_timezone') !== null || $request->header('X-Timezone') !== null
                    ? 'cookie_or_header'
                    : 'default',
                'country' => $region !== null ? 'locale_region' : 'unknown',
            ],
            'effective' => [
                'locale' => $locale,
                'timezone' => $timezone,
                'country_code' => $region,
                'calendar_system' => $calendar,
                'week_starts_on' => $weekStartsOn,
                'use_24_hour_clock' => $use24HourClock,
                'measurement_system' => $measurementSystem,
            ],
            'available' => [
                'locales' => self::SUPPORTED_LOCALES,
                'calendar_systems' => array_column(CalendarSystem::cases(), 'value'),
                'measurement_systems' => ['metric', 'imperial', 'custom'],
                'week_starts_on' => range(0, 6),
            ],
        ];
    }

    public function normalizeLocale(string $locale): string
    {
        $locale = strtolower(str_replace('_', '-', trim($locale)));
        $base = explode('-', $locale)[0];

        return in_array($base, self::SUPPORTED_LOCALES, true) ? $base : 'en';
    }

    private function cookieOrDetectedLocale(Request $request, string $acceptLanguage): string
    {
        $cookie = $request->cookie('arshida_visitor_locale');

        if (is_string($cookie) && $cookie !== '') {
            return $this->normalizeLocale($cookie);
        }

        foreach (preg_split('/,/', $acceptLanguage) ?: [] as $item) {
            $language = trim((string) preg_replace('/;q=[0-9.]+/i', '', $item));

            if ($language !== '') {
                $normalized = $this->normalizeLocale($language);
                if ($normalized !== 'en' || str_starts_with(strtolower($language), 'en')) {
                    return $normalized;
                }
            }
        }

        return 'en';
    }

    private function cookieOrHeaderTimezone(Request $request): string
    {
        $timezone = $request->cookie('arshida_visitor_timezone') ?? $request->header('X-Timezone');

        if (is_string($timezone) && in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            return $timezone;
        }

        return 'UTC';
    }

    private function cookieOrDefault(Request $request, string $key): ?string
    {
        $value = $request->cookie($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function regionFromLocale(string $acceptLanguage, string $locale): ?string
    {
        foreach (preg_split('/,/', $acceptLanguage) ?: [] as $item) {
            $language = trim((string) preg_replace('/;q=[0-9.]+/i', '', $item));
            $parts = preg_split('/-/', $language);

            if (count($parts) >= 2 && strlen((string) end($parts)) === 2 && strtolower((string) $parts[0]) === $locale) {
                return strtoupper((string) end($parts));
            }
        }

        return null;
    }
}
