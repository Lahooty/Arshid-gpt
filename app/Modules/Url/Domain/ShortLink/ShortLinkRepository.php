<?php

declare(strict_types=1);

namespace Modules\Url\Domain\ShortLink;

interface ShortLinkRepository
{
    public function save(ShortLink $shortLink): void;

    public function findByCode(string $tenantId, string $code): ?ShortLink;
}
