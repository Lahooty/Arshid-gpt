<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Business;

use Modules\Settings\Domain\Business\BusinessProfile;

interface BusinessProfileRepository
{
    public function get(string $installationContext): ?BusinessProfile;

    public function save(string $installationContext, BusinessProfile $profile): void;
}
