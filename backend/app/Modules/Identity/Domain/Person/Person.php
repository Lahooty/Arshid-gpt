<?php

declare(strict_types=1);

namespace Modules\Identity\Domain\Person;

use Modules\Settings\Domain\Site\SiteCountryCode;
use Ramsey\Uuid\Uuid;

final readonly class Person
{
    public function __construct(
        public string $id,
        public SiteCountryCode $countryCode,
    ) {
        if (! Uuid::isValid($id)) {
            throw new \InvalidArgumentException('Person id must be a valid UUID.');
        }
    }

    public static function create(SiteCountryCode $countryCode): self
    {
        return new self(Uuid::uuid7()->toString(), $countryCode);
    }
}
