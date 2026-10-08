<?php

declare(strict_types=1);

namespace App\Http\Controllers\Business;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Settings\Application\Business\BusinessProfileRepository;
use Modules\Settings\Application\Business\SaveBusinessProfile;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Domain\Business\BusinessProfile;
use Modules\Settings\Domain\Site\Capability;

final class BusinessProfileController extends Controller
{
    public function show(
        Request $request,
        CurrentAccount $accounts,
        SelectSiteType $siteTypes,
        BusinessProfileRepository $profiles,
    ): JsonResponse {
        $tenantId = $this->tenantId($request, $accounts);
        $this->ensureCommerceSite($tenantId, $siteTypes);

        return response()->json(['profile' => $profiles->get($tenantId)?->toArray()]);
    }

    public function update(
        Request $request,
        CurrentAccount $accounts,
        SelectSiteType $siteTypes,
        BusinessProfileRepository $profiles,
        SaveBusinessProfile $saveProfile,
    ): JsonResponse {
        $tenantId = $this->tenantId($request, $accounts);
        $this->ensureCommerceSite($tenantId, $siteTypes);

        $current = $profiles->get($tenantId);
        $required = $current === null ? 'required' : 'sometimes';

        $validated = $request->validate([
            'entity_type' => [$required, 'string', 'in:individual,organization'],
            'name' => [$required, 'string', 'max:255'],
            'registration_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'national_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'contact_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address' => [$required, 'string', 'max:2000'],
            'phone' => [$required, 'string', 'max:50'],
            'landline' => ['sometimes', 'nullable', 'string', 'max:50'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'employee_count' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000000'],
        ]);

        $attributes = array_merge($current?->toArray() ?? [], $validated);
        $profile = new BusinessProfile(
            entityType: $attributes['entity_type'],
            name: $attributes['name'],
            registrationNumber: $attributes['registration_number'] ?? null,
            nationalId: $attributes['national_id'] ?? null,
            contactName: $attributes['contact_name'] ?? null,
            address: $attributes['address'],
            phone: $attributes['phone'],
            landline: $attributes['landline'] ?? null,
            email: $attributes['email'] ?? null,
            employeeCount: isset($attributes['employee_count']) ? (int) $attributes['employee_count'] : null,
        );

        $saveProfile->execute($tenantId, $profile);

        return response()->json(['profile' => $profile->toArray()]);
    }

    private function tenantId(Request $request, CurrentAccount $accounts): string
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());

        abort_if($account === null, 403, 'Account access denied.');

        return (string) $account->tenant_id;
    }

    private function ensureCommerceSite(string $tenantId, SelectSiteType $siteTypes): void
    {
        $profile = $siteTypes->current($tenantId);

        abort_unless(
            $profile !== null && in_array(Capability::COMMERCE, $profile->capabilities, true),
            409,
            'Business profile is available only for commerce sites.',
        );
    }
}
