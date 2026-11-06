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
