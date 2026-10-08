<?php

declare(strict_types=1);

namespace Tests\Unit\Identity;

use Modules\Identity\Application\Authentication\PhoneNumberNormalizer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PhoneNumberNormalizerTest extends TestCase
{
    public function test_iranian_national_number_uses_iran_region_and_normalizes_to_e164(): void
    {
        $result = (new PhoneNumberNormalizer())->normalize('09121234567', 'IR');

        self::assertSame('+989121234567', $result->e164);
        self::assertSame('98', $result->countryCode);
        self::assertSame('IR', $result->regionCode);
    }

    public function test_russian_number_uses_russia_country_code(): void
    {
        $result = (new PhoneNumberNormalizer())->normalize('+7 912 345-67-89');

        self::assertSame('+79123456789', $result->e164);
        self::assertSame('7', $result->countryCode);
        self::assertSame('RU', $result->regionCode);
    }

    public function test_invalid_number_is_rejected(): void
    {
        $this->expectException(RuntimeException::class);

        (new PhoneNumberNormalizer())->normalize('+98999');
    }

    public function test_ambiguous_national_number_requires_region(): void
    {
        $this->expectException(RuntimeException::class);

        (new PhoneNumberNormalizer())->normalize('09121234567');
    }
}