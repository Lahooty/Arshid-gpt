<?php

declare(strict_types=1);

namespace Modules\Url\Application;

use Illuminate\Support\Str;
use Modules\Url\Domain\ShortLink\ShortLink;
use Modules\Url\Domain\ShortLink\ShortLinkRepository;
use Modules\Url\Domain\Url\UrlIdentityRepository;

final readonly class ShortLinkService
{
    public function __construct(
        private ShortLinkRepository $shortLinks,
        private UrlIdentityRepository $identities,
    ) {}

    public function create(string $tenantId, string $urlIdentityId): ShortLink
    {
        if ($this->identities->findById($tenantId, $urlIdentityId) === null) {
            throw new \DomainException('URL identity not found.');
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = Str::random(8);

            if ($this->shortLinks->findByCode($tenantId, $code) !== null) {
                continue;
            }

            $shortLink = new ShortLink(
                (string) Str::uuid(),
                $tenantId,
                $code,
                $urlIdentityId,
            );

            try {
                $this->shortLinks->save($shortLink);

                return $shortLink;
            } catch (\Throwable $e) {
                if ($attempt === 4) {
                    throw $e;
                }
            }
        }

        throw new \RuntimeException('Unable to allocate a unique short-link code.');
    }
}
