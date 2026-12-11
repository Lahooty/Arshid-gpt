<?php

declare(strict_types=1);

namespace Modules\Identity\Domain\Person;

use InvalidArgumentException;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

final readonly class PersonIdentityKey
{
    private function __construct(public string $value) {}

    public static function from(
        PersonIdentityType $type,
        string $identifier,
        ?string $provider = null,
    ): self {
        $normalized = self::normalizeIdentifier($type, $identifier);
        $providerKey = strtolower(trim((string) $provider));

        if (($type === PersonIdentityType::GOOGLE || $type === PersonIdentityType::APPLE) && $providerKey === '') {
            throw new InvalidArgumentException('Provider is required for external identities.');
        }

        return new self(hash('sha256', implode('|', [$type->value, $providerKey, $normalized])));
    }

    public static function fromPhoneInput(string $identifier, ?string $defaultRegion = null): self
    {
        return self::from(
            PersonIdentityType::PHONE,
            self::normalizePhone($identifier, $defaultRegion),
        );
    }

    public static function normalizeIdentifier(PersonIdentityType $type, string $identifier): string
    {
        $value = trim($identifier);

        if ($value === '') {
            throw new InvalidArgumentException('Identity identifier cannot be empty.');
        }

        return match ($type) {
            PersonIdentityType::EMAIL => strtolower($value),
            PersonIdentityType::PHONE => self::normalizePhone($value),
            PersonIdentityType::GOOGLE,
            PersonIdentityType::APPLE => $value,
        };
    }

    public static function normalizePhone(string $identifier, ?string $defaultRegion = null): string
    {
        $value = strtr(trim($identifier), [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        $value = preg_replace('/[\s().-]+/u', '', $value);

        if ($value === null || $value === '') {
            throw new InvalidArgumentException('Phone identity cannot be empty.');
        }

        $region = $defaultRegion === null ? null : strtoupper(trim($defaultRegion));
        $phoneUtil = PhoneNumberUtil::getInstance();

        if ($region !== null && (
            preg_match('/^[A-Z]{2}$/D', $region) !== 1
            || ! in_array($region, $phoneUtil->getSupportedRegions(), true)
        )) {
            throw new InvalidArgumentException('Phone region must be a supported ISO 3166-1 alpha-2 region.');
        }

        if (! str_starts_with($value, '+') && $region === null) {
            throw new InvalidArgumentException('A default ISO region is required for national phone numbers.');
        }

        try {
            $phoneNumber = $phoneUtil->parse($value, $region);
        } catch (NumberParseException $exception) {
            throw new InvalidArgumentException('Phone identity is not a valid international phone number.', previous: $exception);
        }

        if (! $phoneUtil->isValidNumber($phoneNumber)) {
            throw new InvalidArgumentException('Phone identity is not a valid international phone number.');
        }

        return $phoneUtil->format($phoneNumber, PhoneNumberFormat::E164);
    }
}
