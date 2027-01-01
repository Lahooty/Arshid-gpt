<?php

declare(strict_types=1);

namespace Tests\Unit\Identity;

use InvalidArgumentException;
use Modules\Identity\Domain\Person\Person;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PersonTest extends TestCase
{
    public function test_creates_a_person_with_an_uppercase_iso_alpha_two_country_code(): void
    {
        $person = Person::create('AZ');

        self::assertNotSame('', $person->id);
        self::assertSame('AZ', $person->countryCode);
    }

    #[DataProvider('invalidCountryCodes')]
    public function test_rejects_malformed_country_codes(string $countryCode): void
    {
        $this->expectException(InvalidArgumentException::class);

        Person::create($countryCode);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidCountryCodes(): iterable
    {
        yield 'empty' => [''];
        yield 'lowercase' => ['az'];
        yield 'too long' => ['AZE'];
        yield 'numeric' => ['1A'];
        yield 'leading space' => [' A'];
    }

    public function test_rejects_invalid_person_identifiers(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Person('not-a-uuid', 'AZ');
    }
}
