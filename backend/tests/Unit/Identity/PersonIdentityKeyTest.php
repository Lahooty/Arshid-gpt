<?php

declare(strict_types=1);

namespace Tests\Unit\Identity;

use InvalidArgumentException;
use Modules\Identity\Domain\Person\PersonIdentityKey;
use Modules\Identity\Domain\Person\PersonIdentityType;
use PHPUnit\Framework\TestCase;

final class PersonIdentityKeyTest extends TestCase
{
    public function test_creates_the_same_key_for_equivalent_emails(): void
    {
        $this->assertSame(
            PersonIdentityKey::from(PersonIdentityType::EMAIL, ' AMIR@Example.COM ')->value,
            PersonIdentityKey::from(PersonIdentityType::EMAIL, 'amir@example.com')->value,
        );
    }

    public function test_normalizes_phone_identities_to_e164_before_hashing(): void
    {
        $this->assertSame(
            PersonIdentityKey::from(PersonIdentityType::PHONE, '+98 912-123-4567')->value,
            PersonIdentityKey::from(PersonIdentityType::PHONE, '+989121234567')->value,
        );
    }

    public function test_normalizes_persian_and_arabic_phone_digits_before_hashing(): void
    {
        $expected = PersonIdentityKey::from(PersonIdentityType::PHONE, '+989121234567')->value;

        $this->assertSame(
            $expected,
            PersonIdentityKey::from(PersonIdentityType::PHONE, '+۹۸ ۹۱۲-۱۲۳-۴۵۶۷')->value,
        );
        $this->assertSame(
            $expected,
            PersonIdentityKey::from(PersonIdentityType::PHONE, '+٩٨ ٩١٢-١٢٣-٤٥٦٧')->value,
        );
    }

    public function test_normalizes_national_numbers_using_the_selected_iso_region(): void
    {
        $this->assertSame(
            PersonIdentityKey::from(PersonIdentityType::PHONE, '+989121234567')->value,
            PersonIdentityKey::fromPhoneInput('۰۹۱۲۱۲۳۴۵۶۷', 'IR')->value,
        );

        $this->assertSame(
            PersonIdentityKey::from(PersonIdentityType::PHONE, '+442079460018')->value,
            PersonIdentityKey::fromPhoneInput('020 7946 0018', 'GB')->value,
        );
    }

    public function test_requires_a_region_for_national_phone_numbers(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PersonIdentityKey::fromPhoneInput('09121234567');
    }

    public function test_rejects_unsupported_phone_regions(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PersonIdentityKey::fromPhoneInput('09121234567', 'ZZ');
    }

    public function test_rejects_invalid_phone_numbers_using_country_metadata(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PersonIdentityKey::fromPhoneInput('12345', 'IR');
    }

    public function test_requires_a_provider_for_external_identities(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PersonIdentityKey::from(PersonIdentityType::GOOGLE, 'subject');
    }

    public function test_rejects_non_e164_phone_identities(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PersonIdentityKey::from(PersonIdentityType::PHONE, '09121234567');
    }
}
