<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Url;

use InvalidArgumentException;

final readonly class UrlSettings
{
    /**
     * @param array<string, string> $patterns
     */
    public function __construct(
        public string $homepagePath,
        public array $patterns,
        public string $trailingSlashPolicy = 'never',
        public bool $lowercaseSlugs = true,
        public bool $redirectOnSlugChange = true,
    ) {
        self::validatePath($homepagePath, true);

        foreach ($patterns as $key => $pattern) {
            UrlPatternKey::tryFrom($key) ?? throw new InvalidArgumentException('Unknown URL pattern key.');
            self::validatePattern($pattern);
        }

        if (! in_array($trailingSlashPolicy, ['never', 'always'], true)) {
            throw new InvalidArgumentException('Invalid trailing slash policy.');
        }
    }

    public static function defaults(): self
    {
        return new self('/', UrlPatternKey::defaults());
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public static function fromArray(array $attributes): self
    {
        $defaults = self::defaults();
        $patterns = $attributes['patterns'] ?? $defaults->patterns;
        if (! is_array($patterns)) {
            throw new InvalidArgumentException('URL patterns must be an object.');
        }

        $normalized = [];
        foreach ($patterns as $key => $value) {
            if (! is_string($key) || ! is_string($value)) {
                throw new InvalidArgumentException('URL pattern keys and values must be strings.');
            }
            $normalized[$key] = $value;
        }

        return new self(
            homepagePath: is_string($attributes['homepage_path'] ?? null) ? $attributes['homepage_path'] : '/',
            patterns: [...$defaults->patterns, ...$normalized],
            trailingSlashPolicy: is_string($attributes['trailing_slash_policy'] ?? null) ? $attributes['trailing_slash_policy'] : 'never',
            lowercaseSlugs: is_bool($attributes['lowercase_slugs'] ?? null) ? $attributes['lowercase_slugs'] : true,
            redirectOnSlugChange: is_bool($attributes['redirect_on_slug_change'] ?? null) ? $attributes['redirect_on_slug_change'] : true,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'homepage_path' => $this->homepagePath,
            'patterns' => $this->patterns,
            'trailing_slash_policy' => $this->trailingSlashPolicy,
            'lowercase_slugs' => $this->lowercaseSlugs,
            'redirect_on_slug_change' => $this->redirectOnSlugChange,
        ];
    }

    private static function validatePattern(string $pattern): void
    {
        self::validatePath($pattern);
        preg_match_all('/\{([a-z_]+)\}/', $pattern, $matches);
        foreach ($matches[1] as $placeholder) {
            if ($placeholder !== 'slug') {
                throw new InvalidArgumentException('Unsupported URL pattern placeholder.');
            }
        }
        if (str_contains($pattern, '//')) {
            throw new InvalidArgumentException('URL pattern cannot contain duplicate slashes.');
        }
    }

    private static function validatePath(string $path, bool $allowRoot = false): void
    {
        if ($path === '/' && $allowRoot) {
            return;
        }
        if ($path === '' || $path[0] !== '/' || str_contains($path, '?') || str_contains($path, '#')) {
            throw new InvalidArgumentException('URL path must be a relative path beginning with /.');
        }
        if (str_contains($path, '//')) {
            throw new InvalidArgumentException('URL path cannot contain duplicate slashes.');
        }
    }
}
