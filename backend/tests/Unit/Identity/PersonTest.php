<?php

declare(strict_types=1);

namespace Tests\\Unit\\Identity;

use InvalidArgumentException;
use Modules\\Identity\\Domain\\Person\\Person;
use PHPUnit\\Framework\\TestCase;

final class PersonTest extends TestCase
{
    public function test_creates_a_person_with_an_uppercase_iso_alpha_two_country_code(): void
    {
        $person = Person::create('AZ');

        self::assertNotSame('', $person->id);
        self::assertSame('AZ', $person->countryCode);
    }

    public function test_rejects_malformed_country_codes(): void
    {
        foreach (['', 'az', 'AZE', '1A', ' A'] as $countryCode) {
            try {
                Person::create($countryCode);
                self::fail('Expected malformed country code to be rejected: '.$countryCode);
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_rejects_invalid_person_identifiers(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Person('not-a-uuid', 'AZ');
    }
}
