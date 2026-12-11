<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Business;

use Modules\Settings\Domain\Business\BusinessProfile;

final readonly class SaveBusinessProfile
{
    public function __construct(private BusinessProfileRepository $profiles) {}

    public function execute(string $installationContext, BusinessProfile $profile): BusinessProfile
    {
        $this->profiles->save($installationContext, $profile);

        return $profile;
    }
}
