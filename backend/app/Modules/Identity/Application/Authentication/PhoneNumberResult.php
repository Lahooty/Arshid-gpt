<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Authentication;

final readonly class PhoneNumberResult
{
    public function __construct(
        public string $e164,
        public string $countryCode,
        public string $regionCode,
    ) {
    }
}
