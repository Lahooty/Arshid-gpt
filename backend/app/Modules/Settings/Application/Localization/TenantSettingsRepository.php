<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Localization;

interface TenantSettingsRepository
{
    /** @return array<string, mixed> */
    public function get(string $tenantId): array;

    /** @param array<string, mixed> $attributes */
    public function update(string $tenantId, array $attributes): void;
}
