<?php

declare(strict_types=1);

namespace Modules\\Settings\\Application\\Url;

use Modules\\Settings\\Domain\\Url\\UrlSettings;

interface TenantUrlSettingsRepository
{
    public function get(): UrlSettings;
    public function save(UrlSettings $settings): void;
}
