<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Site;

use InvalidArgumentException;

final readonly class SiteDomain
{
    public function __construct(
        public string $hostname,
        public bool $isPrimary = true,
        public bool $httpsOnly = true,
        public ?string $verificationMethod = null,
        public ?string $verificationToken = null,
    ) {
        $hostname = trim(strtolower($hostname));

        if ($hostname === '' || filter_var('https://'.$hostname, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('A valid domain hostname is required.');
        }

        if (str_contains($hostname, '/') || str_contains($hostname, '?') || str_contains($hostname, '#')) {
            throw new InvalidArgumentException('Domain hostname must not contain a path or query string.');
        }

        if ($verificationMethod !== null && ! in_array($verificationMethod, ['dns', 'file', 'meta'], true)) {
            throw new InvalidArgumentException('Invalid domain verification method.');
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'hostname' => trim(strtolower($this->hostname)),
            'is_primary' => $this->isPrimary,
            'https_only' => $this->httpsOnly,
            'verification_method' => $this->verificationMethod,
            'verification_token' => $this->verificationToken,
        ];
    }

    /** @return array<string, mixed> */
    public function toPublicArray(): array
    {
        return [
            'hostname' => trim(strtolower($this->hostname)),
            'is_primary' => $this->isPrimary,
            'https_only' => $this->httpsOnly,
            'verification_method' => $this->verificationMethod,
            'verification_token_configured' => $this->verificationToken !== null && $this->verificationToken !== '',
        ];
    }
}
