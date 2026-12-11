<?php

declare(strict_types=1);

namespace Modules\Url\Application;

use Modules\Url\Domain\Url\UrlIdentity;
use Modules\Url\Domain\Url\UrlIdentityRepository;

final readonly class SitemapService
{
    public function __construct(
        private UrlIdentityRepository $identities,
    ) {}

    /** @return list<UrlIdentity> */
    public function entries(string $tenantId, ?string $contentType = null): array
    {
        return $this->identities->indexable($tenantId, $contentType);
    }

    /** @return list<string> */
    public function contentTypes(string $tenantId): array
    {
        $types = [];

        foreach ($this->identities->indexable($tenantId) as $identity) {
            $types[$identity->contentType] = true;
        }

        $types = array_keys($types);
        sort($types);

        return $types;
    }
}
