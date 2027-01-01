<?php

declare(strict_types=1);

namespace Modules\Settings\Integration\Contracts;

use Modules\Settings\Domain\Url\UrlSettings;

interface SiteUrlSettingsLookup
{
    public function get(): UrlSettings;
}
