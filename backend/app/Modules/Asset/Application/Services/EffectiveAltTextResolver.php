<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use Modules\Asset\Domain\Media\EffectiveAltTextPolicy;

final class EffectiveAltTextResolver
{
    private EffectiveAltTextPolicy $policy;

    public function __construct()
    {
        $this->policy = new EffectiveAltTextPolicy;
    }

    public function resolve(
        ?string $override,
        bool $overrideSet,
        ?string $contentHeading,
    ): string {
        return $this->policy->resolve($override, $overrideSet, $contentHeading);
    }
}
