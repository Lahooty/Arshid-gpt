<?php

declare(strict_types=1);

namespace Modules\\Identity\\Domain\\Person;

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
            throw new \\InvalidArgumentException('Provider is required for external identities.');
        }

        return new self(hash('sha256', implode('|', [$type->value, $providerKey, $normalized])));
    }

    public static function normalizeIdentifier(PersonIdentityType $type, string $identifier): string
    {
        $value = trim($identifier);

        if ($value === '') {
            throw new \\InvalidArgumentException('Identity identifier cannot be empty.');
        }

        return match ($type) {
            PersonIdentityType::EMAIL => strtolower($value),
            PersonIdentityType::PHONE => self::normalizePhone($value),
            PersonIdentityType::GOOGLE,
            PersonIdentityType::APPLE => $value,
        };
    }

    private static function normalizePhone(string $value): string
    {
        $value = strtr($value, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        $normalized = preg_replace('/[\\\\s().-]+/', '', $value);

        if ($normalized === null || preg_match('/^\\\\+[1-9]\\\\d{7,14}$/', $normalized) !== 1) {
            throw new \\InvalidArgumentException('Phone identity must use E.164 format.');
        }

        return $normalized;
    }
}
