<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\Authorization\AuthorizationService;
use Modules\Settings\Application\Localization\TenantSettingsRepository;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Application\Site\SiteCountryRepository;
use Modules\Settings\Domain\Calendar\CalendarSystem;
use Modules\Settings\Domain\Site\SiteCountry;
use Modules\Settings\Domain\Site\SiteType;
use Modules\Settings\Domain\Site\SiteTypeChangeWarning;

final class SiteSettingsController extends Controller
{
    public function show(
        Request $request,
        CurrentAccount $accounts,
        SelectSiteType $siteTypes,
        SiteCountryRepository $countries,
        TenantSettingsRepository $settings,
    ): JsonResponse {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());

        abort_if($account === null, 403, 'Account access denied.');

        $tenantId = (string) $account->tenant_id;

        return response()->json([
            'site_type' => $siteTypes->current($tenantId),
            'country' => $countries->get($tenantId),
            'localization' => $settings->get($tenantId),
        ]);
    }

    public function update(
        Request $request,
        CurrentAccount $accounts,
        SelectSiteType $siteTypes,
        SiteCountryRepository $countries,
        TenantSettingsRepository $settings,
        AuthorizationService $authorization,
    ): JsonResponse {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());

        abort_if($account === null, 403, 'Account access denied.');

        $validated = $request->validate([
            'site_type' => ['sometimes', 'string'],
            'confirm_site_type_change' => ['sometimes', 'boolean'],
            'confirm_irreversible_deletion' => ['sometimes', 'boolean'],
            'country_code' => ['sometimes', 'string', 'size:2'],
            'timezone' => ['sometimes', 'string', 'max:64'],
            'calendar_system' => ['sometimes', 'string'],
            'locale' => ['sometimes', 'string', 'max:20'],
            'week_starts_on' => ['sometimes', 'integer', 'between:0,6'],
            'use_24_hour_clock' => ['sometimes', 'boolean'],
            'region' => ['sometimes', 'nullable', 'string', 'max:255'],
            'city' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $tenantId = (string) $account->tenant_id;

        if (isset($validated['site_type'])) {
            abort_unless(
                $authorization->allows(
                    $tenantId,
                    (int) $request->user()->getAuthIdentifier(),
                    'settings.site.type.change',
                ),
                403,
                'Only the site owner or a user explicitly delegated by the owner may change the site type.',
            );

            $siteType = SiteType::tryFrom($validated['site_type']);

            abort_if($siteType === null, 422, 'Invalid site type.');

            $current = $siteTypes->current($tenantId);
            $warning = SiteTypeChangeWarning::between($current?->siteType, $siteType);

            if ($warning !== null && ! ($validated[$warning->confirmationField] ?? false)) {
                return response()->json([
                    'error' => [
                        'code' => 'SITE_TYPE_CHANGE_CONFIRMATION_REQUIRED',
                        'message' => 'Confirm the site type change after reviewing its warning.',
                    ],
                    'current_site_type' => $current?->siteType->value,
                    'requested_site_type' => $siteType->value,
                    'warning' => $warning->toArray(),
                ], 409);
            }

            $siteTypes->execute($tenantId, $siteType);
        }

        if (isset($validated['country_code'])) {
            $countries->save($tenantId, new SiteCountry($validated['country_code']));
        }

        $localization = array_intersect_key(
            $validated,
            array_flip([
                'timezone',
                'calendar_system',
                'locale',
                'week_starts_on',
                'use_24_hour_clock',
                'region',
                'city',
            ]),
        );

        if (isset($localization['timezone'])) {
            abort_if(
                ! in_array($localization['timezone'], DateTimeZone::listIdentifiers(), true),
                422,
                'Invalid IANA timezone.',
            );
        }

        if (isset($localization['calendar_system'])) {
            abort_if(
                CalendarSystem::tryFrom($localization['calendar_system']) === null,
                422,
                'Invalid calendar system.',
            );
        }

        if ($localization !== []) {
            $settings->update($tenantId, $localization);
        }

        return $this->show($request, $accounts, $siteTypes, $countries, $settings);
    }
}
