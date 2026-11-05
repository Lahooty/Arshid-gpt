<?php

declare(strict_types=1);

namespace Modules\Url\Domain\Url;

use InvalidArgumentException;

final readonly class UrlPattern
{
    private const TOKEN_PATTERN = '/\{([a-z][a-z0-9_]*)\}/';

    /** @var list<string> */
    private const TOKENS = [
        'prefix',
        'content_type',
        'slug',
        'public_id',
        'year',
        'month',
        'day',
        'hour',
        'minute',
        'second',
        'warehouse_type',
        'warehouse',
        'floor',
        'row',
        'shelf',
        'bin',
        'brand',
        'category',
        'subcategory',
        'custom_code',
        'custom',
    ];

    private function __construct(public string $template) {}

    public static function default(): self
    {
        return new self('/{content_type}/{slug}/{public_id}');
    }

    public static function fromString(string $template): self
    {
        $hasTrailingSlash = str_ends_with($template, '/') && trim($template, '/') !== '';
        $template = '/'.trim($template, '/');

        if ($template === '/') {
            throw new InvalidArgumentException('URL pattern cannot be empty.');
        }

        preg_match_all(self::TOKEN_PATTERN, $template, $matches);
        $tokens = $matches[1];

        if ($tokens === []) {
            throw new InvalidArgumentException('URL pattern must contain at least one token.');
        }

        foreach ($tokens as $token) {
            if (! in_array($token, self::TOKENS, true)) {
                throw new InvalidArgumentException(sprintf('Unsupported URL pattern token: %s', $token));
            }
        }

        if (count($tokens) !== count(array_unique($tokens))) {
            throw new InvalidArgumentException('URL pattern cannot repeat a token.');
        }

        if (! in_array('public_id', $tokens, true)) {
            throw new InvalidArgumentException('URL pattern must contain the immutable public_id token.');
        }

        return new self($hasTrailingSlash ? $template.'/' : $template);
    }

    /** @param array<string, string> $values */
    public function render(array $values): string
    {
        $path = preg_replace_callback(
            self::TOKEN_PATTERN,
            static function (array $match) use ($values): string {
                $token = $match[1];

                if (! array_key_exists($token, $values) || $values[$token] === '') {
                    throw new InvalidArgumentException(sprintf('Missing URL pattern value: %s', $token));
                }

                return self::normalizeSegment($token, $values[$token]);
            },
            $this->template,
        );

        if (! is_string($path)) {
            throw new InvalidArgumentException('Unable to render URL pattern.');
        }

        $rendered = '/'.trim($path, '/');

        return str_ends_with($this->template, '/') ? $rendered.'/' : $rendered;
    }

    /** @return list<string> */
    public function tokens(): array
    {
        preg_match_all(self::TOKEN_PATTERN, $this->template, $matches);

        return array_values(array_unique($matches[1]));
    }

    private static function normalizeSegment(string $token, string $value): string
    {
        if (in_array($token, ['public_id', 'year', 'month', 'day', 'hour', 'minute', 'second'], true)) {
            return rawurlencode($value);
        }

        return Slug::fromString($value, $token === 'slug' ? false : true)->value;
    }
}
