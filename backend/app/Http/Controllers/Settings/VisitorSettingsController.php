<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Modules\Settings\Application\Localization\VisitorLocalizationResolver;
use Modules\Settings\Domain\Calendar\CalendarSystem;
use Modules\Settings\Domain\Measurement\MeasurementSystem;

final class VisitorSettingsController extends Controller
{
    public function __construct(
        private readonly VisitorLocalizationResolver $resolver,
    ) {
    }

    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->resolver->resolve($request),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = Validator::make($request->all(), [
            'locale' => ['sometimes', 'string', 'max:20'],
            'timezone' => ['sometimes', 'string', 'max:64'],
            'calendar_system' => ['sometimes', 'string', 'max:20'],
            'week_starts_on' => ['sometimes', 'integer', 'between:0,6'],
            'use_24_hour_clock' => ['sometimes', 'boolean'],
            'measurement_system' => ['sometimes', 'string', 'max:20'],
        ])->validate();

        if (isset($validated['locale'])) {
            $validated['locale'] = $this->resolver->normalizeLocale($validated['locale']);
        }

        if (isset($validated['timezone']) && ! in_array($validated['timezone'], \DateTimeZone::listIdentifiers(), true)) {
            abort(422, 'Invalid IANA timezone.');
        }

        if (isset($validated['calendar_system'])) {
            CalendarSystem::from($validated['calendar_system']);
        }

        if (isset($validated['measurement_system'])) {
            MeasurementSystem::from($validated['measurement_system']);
        }

        $response = response()->json([
            'data' => $this->resolver->resolve($request),
            'saved' => array_keys($validated),
        ]);

        $cookieMap = [
            'locale' => 'arshida_visitor_locale',
            'timezone' => 'arshida_visitor_timezone',
            'calendar_system' => 'arshida_visitor_calendar',
            'week_starts_on' => 'arshida_visitor_week_start',
            'use_24_hour_clock' => 'arshida_visitor_24h',
            'measurement_system' => 'arshida_visitor_measurement',
        ];

        foreach ($validated as $field => $value) {
            $response->withCookie(cookie(
                $cookieMap[$field],
                is_bool($value) ? ($value ? '1' : '0') : (string) $value,
                60 * 24 * 365,
                '/',
                null,
                config('session.secure'),
                true,
                false,
                config('session.same_site', 'lax'),
            ));
        }

        return $response;
    }
}
