<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Url;

use Modules\Settings\Domain\Url\UrlSettings;
use Modules\Settings\Integration\Contracts\SiteUrlSettingsLookup;

interface SiteUrlSettingsRepository extends SiteUrlSettingsLookup
{
    public function save(UrlSettings $settings): void;
}
