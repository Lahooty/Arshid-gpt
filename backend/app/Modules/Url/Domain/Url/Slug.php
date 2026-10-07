<?php

declare(strict_types=1);

namespace Modules\Url\Domain\Url;

use InvalidArgumentException;

final readonly class Slug
{
    private function __construct(
        public string $value,
    ) {}

    public static function fromString(string $value): self
    {
        $value = trim(mb_strtolower($value));
        $value = self::normalizePersianArabicCharacters($value);
        $value = self::normalizeDigits($value);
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

    private static function normalizeDigits(string $value): string
    {
        return strtr($value, [
            '۰' => '0',
            '۱' => '1',
            '۲' => '2',
            '۳' => '3',
            '۴' => '4',
            '۵' => '5',
            '۶' => '6',
            '۷' => '7',
            '۸' => '8',
            '۹' => '9',
            '٠' => '0',
            '١' => '1',
            '٢' => '2',
            '٣' => '3',
            '٤' => '4',
            '٥' => '5',
            '٦' => '6',
            '٧' => '7',
            '٨' => '8',
            '٩' => '9',
        ]);
    }
}
