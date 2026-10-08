<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Url;

use Modules\Settings\Domain\Url\UrlSettings;

interface TenantUrlSettingsRepository
{
    public function get(string $tenantId): UrlSettings;

    public function save(string $tenantId, UrlSettings $settings): void;
}

