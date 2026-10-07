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
        $value = preg_replace('/\s+/u', '-', $value) ?? '';
        $value = preg_replace('/[^\p{L}\p{N}-]+/u', '-', $value) ?? '';
        $value = preg_replace('/-+/u', '-', $value) ?? '';
        $value = trim($value, '-');

        if ($value === '') {
            throw new InvalidArgumentException('SEO slug must contain at least one letter or number.');
        }

        return new self($value);
    }
}
