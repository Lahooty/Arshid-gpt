<?php

declare(strict_types=1);

namespace Modules\Url\Domain\Url;

use InvalidArgumentException;

final readonly class Slug
{
    private function __construct(
        public string $value,
    ) {}

    public static function fromString(string $value, bool $lowercase = true): self
    {
        $value = trim($lowercase ? mb_strtolower($value) : $value);
        $value = self::normalizePersianArabicCharacters($value);
        $value = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}]+/u', '', $value) ?? '';
        $value = preg_replace('/[\s\x{200C}\x{200D}]+/u', '-', $value) ?? '';
        $value = preg_replace('/[^\p{L}\p{N}-]+/u', '-', $value) ?? '';
        $value = preg_replace('/-+/u', '-', $value) ?? '';
        $value = trim($value, '-');

        if ($value === '') {
            throw new InvalidArgumentException('SEO slug must contain at least one letter or number.');
        }

        return new self($value);
    }

    private static function normalizePersianArabicCharacters(string $value): string
    {
        return strtr($value, [
            'ي' => 'ی',
            'ى' => 'ی',
            'ك' => 'ک',
            'ۀ' => 'ه',
            'ة' => 'ه',
        ]);
    }
}
