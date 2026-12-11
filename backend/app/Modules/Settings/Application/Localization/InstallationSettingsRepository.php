<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Localization;

interface InstallationSettingsRepository
{
    /** @return array<string, mixed> */
    public function get(string $installationContext): array;

    /** @param array<string, mixed> $attributes */
    public function update(string $installationContext, array $attributes): void;
}
