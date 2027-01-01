<?php

declare(strict_types=1);

namespace Modules\\Identity\\Domain\\Person;

use InvalidArgumentException;
use Ramsey\\Uuid\\Uuid;

final readonly class Person
{
    public function __construct(
        public string $id,
        public string $countryCode,
    ) {
        if (! Uuid::isValid($id)) {
            throw new InvalidArgumentException('Person id must be a valid UUID.');
        }

        if (preg_match('/^[A-Z]{2}$/D', $countryCode) !== 1) {
            throw new InvalidArgumentException('Person country code must be an uppercase ISO alpha-2 code.');
        }
    }

    public static function create(string $countryCode): self
    {
        return new self(Uuid::uuid7()->toString(), $countryCode);
    }
}
