<?php

declare(strict_types=1);

namespace Modules\Url\Application;

use Modules\Url\Domain\Url\UrlPattern;

final class UrlPatternService
{
    public function validate(string $pattern): UrlPattern
    {
        return UrlPattern::fromString($pattern);
    }

    public function default(): UrlPattern
    {
        return UrlPattern::default();
    }
}
