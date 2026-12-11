<?php

declare(strict_types=1);

namespace Modules\Url\Domain\ShortLink;

use InvalidArgumentException;

final readonly class ShortLink
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $code,
        public string $urlIdentityId,
    ) {
        if ($code === '' || $urlIdentityId === '' || $tenantId === '') {
            throw new InvalidArgumentException('Short-link identity is incomplete.');
        }
    }
}
