<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Jobs\ReconcileSiteTypeDowngrade;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Authorization\AuthorizationService;
use Modules\Settings\Application\Localization\InstallationSettingsRepository;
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
        SelectSiteType $siteTypes,
        SiteCountryRepository $countries,
        InstallationSettingsRepository $settings,
    ): JsonResponse {
        $installationContext = '';

        return response()->json([
            'site_type' => $siteTypes->current($installationContext),
            'country' => $countries->get($installationContext),
            'localization' => $settings->get($installationContext),
        ]);
    }

    public function update(
        Request $request,
        SelectSiteType $siteTypes,
        SiteCountryRepository $countries,
        InstallationSettingsRepository $settings,
        AuthorizationService $authorization,
    ): JsonResponse {
        $validated = $request->validate([
            'site_type' => ['sometimes', 'string'],
            'confirm_site_type_change' => ['sometimes', 'boolean'],
            'confirm_irreversible_deletion' => ['sometimes', 'boolean'],
            'confirm_group_migration' => ['sometimes', 'boolean'],
            'country_code' => ['sometimes', 'string', 'size:2'],
            'timezone' => ['sometimes', 'string', 'max:64'],
            'calendar_system' => ['sometimes', 'string'],
            'locale' => ['sometimes', 'string', 'max:20'],
            'week_starts_on' => ['sometimes', 'integer', 'between:0,6'],
            'use_24_hour_clock' => ['sometimes', 'boolean'],
            'region' => ['sometimes', 'nullable', 'string', 'max:255'],
            'city' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $installationContext = '';
        $actorId = (int) $request->user()->getAuthIdentifier();
        $isOwner = DB::table('identity_site_owner')->where('user_id', $actorId)->exists();

        if (isset($validated['site_type'])) {
            abort_unless(
                $authorization->allows($actorId, 'settings.site.type.change'),
                403,
                'Only the site owner or a user explicitly delegated by the owner may change the site type.',
            );

            $siteType = SiteType::tryFrom($validated['site_type']);
            abort_if($siteType === null, 422, 'Invalid site type.');

            $current = $siteTypes->current($installationContext);
            $warning = SiteTypeChangeWarning::between($current?->siteType, $siteType);

            if ($current !== null && $current->siteType !== $siteType) {
                $oldCapabilities = array_map(static fn ($capability): string => $capability->value, $current->siteType->capabilities());
                $newCapabilities = array_map(static fn ($capability): string => $capability->value, $siteType->capabilities());
                $removesCapabilities = array_diff($oldCapabilities, $newCapabilities) !== [];

                if ($removesCapabilities) {
                    abort_unless($isOwner, 403, 'Only the Owner may approve a site downgrade.');

                    if ($warning !== null && ($validated[$warning->confirmationField] ?? false) === false) {
                        return response()->json([
                            'error' => ['code' => 'SITE_TYPE_CHANGE_CONFIRMATION_REQUIRED'],
                            'warning' => $warning->toArray(),
                        ], 409);
                    }

                    if (($validated['confirm_group_migration'] ?? false) === false) {
                        return response()->json([
                            'error' => ['code' => 'SITE_TYPE_GROUP_MIGRATION_CONFIRMATION_REQUIRED'],
                            'confirmation_field' => 'confirm_group_migration',
                            'requires_owner_confirmation' => true,
                        ], 409);
                    }
                } elseif ($warning !== null && ($validated[$warning->confirmationField] ?? false) === false) {
                    return response()->json([
                        'error' => ['code' => 'SITE_TYPE_CHANGE_CONFIRMATION_REQUIRED', 'message' => 'Confirm the site type change after reviewing its warning.'],
                        'current_site_type' => $current->siteType->value,
                        'requested_site_type' => $siteType->value,
                        'warning' => $warning->toArray(),
                    ], 409);
                }

                $localizationFields = ['country_code', 'timezone', 'calendar_system', 'locale', 'week_starts_on', 'use_24_hour_clock', 'region', 'city'];
                abort_if(array_intersect_key($validated, array_flip($localizationFields)) !== [], 422, 'Submit site type migration separately from localization changes.');

                try {
                    [$id, $total] = DB::transaction(function () use ($siteTypes, $installationContext, $current, $siteType, $actorId): array {
                        DB::table('site_profiles')->where('id', 1)->lockForUpdate()->first();

                        $lockedCurrent = $siteTypes->current($installationContext);
                        abort_if(
                            $lockedCurrent?->siteType !== $current->siteType,
                            409,
                            'The site type changed while this request was being processed. Refresh and retry.',
                        );

                        abort_if(
                            DB::table('identity_site_type_migrations')->whereIn('status', ['running', 'failed'])->exists(),
                            409,
                            'A site type migration is already active or requires recovery.',
                        );

                        $total = DB::table('users')->count();
                        $id = DB::table('identity_site_type_migrations')->insertGetId([
                            'from_type' => $lockedCurrent->siteType->value,
                            'target_type' => $siteType->value,
                            'status' => 'running',
                            'active_lock' => 'site-type-change',
                            'requested_by_user_id' => $actorId,
                            'approved_by_user_id' => $actorId,
                            'last_user_id' => 0,
                            'total_members' => $total,
                            'processed_members' => 0,
                            'started_at' => now(),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);

                        return [(int) $id, $total];
                    });
                } catch (QueryException $exception) {
                    if (DB::table('identity_site_type_migrations')->where('active_lock', 'site-type-change')->exists()) {
                        abort(409, 'A site type migration is already active or requires recovery.');
                    }

                    throw $exception;
                }

                ReconcileSiteTypeDowngrade::dispatch($id);

                return response()->json([
                    'migration_id' => $id,
                    'status' => 'running',
                    'current_site_type' => $current->siteType->value,
                    'target_site_type' => $siteType->value,
                    'processed_members' => 0,
                    'total_members' => $total,
                ], 202);
            }

            if ($warning !== null && ($validated[$warning->confirmationField] ?? false) === false) {
                return response()->json([
                    'error' => ['code' => 'SITE_TYPE_CHANGE_CONFIRMATION_REQUIRED', 'message' => 'Confirm the site type change after reviewing its warning.'],
                    'current_site_type' => $current?->siteType->value,
                    'requested_site_type' => $siteType->value,
                    'warning' => $warning->toArray(),
                ], 409);
            }

            $siteTypes->execute($installationContext, $siteType);
        }

        if (isset($validated['country_code'])) {
            $countries->save($installationContext, new SiteCountry($validated['country_code']));
        }

        $localization = array_intersect_key($validated, array_flip([
            'timezone', 'calendar_system', 'locale', 'week_starts_on', 'use_24_hour_clock', 'region', 'city',
        ]));

        if (isset($localization['timezone'])) {
            abort_if(in_array($localization['timezone'], DateTimeZone::listIdentifiers(), true) === false, 422, 'Invalid IANA timezone.');
        }
        if (isset($localization['calendar_system'])) {
            abort_if(CalendarSystem::tryFrom($localization['calendar_system']) === null, 422, 'Invalid calendar system.');
        }
        if ($localization !== []) {
            $settings->update($installationContext, $localization);
        }

        return $this->show($request, $siteTypes, $countries, $settings);
    }
}
