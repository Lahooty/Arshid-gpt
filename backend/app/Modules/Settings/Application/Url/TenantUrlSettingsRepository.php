<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Url;

use Modules\Settings\Domain\Url\UrlSettings;

interface TenantUrlSettingsRepository
{
    public function get(string $installationContext): UrlSettings;

    public function save(string $installationContext, UrlSettings $settings): void;
}
