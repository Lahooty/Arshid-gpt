<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence;

use Modules\Settings\Application\Business\BusinessProfileRepository;
use Modules\Settings\Domain\Business\BusinessProfile;
use Modules\Settings\Infrastructure\Persistence\Models\TenantBusinessProfile;

final class EloquentBusinessProfileRepository implements BusinessProfileRepository
{
    public function get(string $tenantId): ?BusinessProfile
    {
        $model = TenantBusinessProfile::query()
            ->where('tenant_id', $tenantId)
            ->first();

        if ($model === null) {
            return null;
        }

        return new BusinessProfile(
            entityType: (string) $model->entity_type,
            name: (string) $model->name,
            registrationNumber: $model->registration_number !== null ? (string) $model->registration_number : null,
            nationalId: $model->national_id !== null ? (string) $model->national_id : null,
            contactName: $model->contact_name !== null ? (string) $model->contact_name : null,
            address: (string) $model->address,
            phone: (string) $model->phone,
            landline: $model->landline !== null ? (string) $model->landline : null,
            email: $model->email !== null ? (string) $model->email : null,
            employeeCount: $model->employee_count !== null ? (int) $model->employee_count : null,
        );
    }

    public function save(string $tenantId, BusinessProfile $profile): void
    {
        TenantBusinessProfile::query()->updateOrCreate(
            ['tenant_id' => $tenantId],
            $profile->toArray(),
        );
    }
}
