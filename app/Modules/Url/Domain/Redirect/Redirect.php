<?php

declare(strict_types=1);

namespace Modules\Url\Domain\Redirect;

use InvalidArgumentException;

final readonly class Redirect
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $sourcePath,
        public string $destinationPath,
        public int $statusCode = 301,
        public ?string $urlIdentityId = null,
    ) {
        if ($sourcePath === '' || $destinationPath === '') {
            throw new InvalidArgumentException('Redirect source and destination are required.');
        }

        if ($sourcePath === $destinationPath) {
            throw new InvalidArgumentException('Redirect source and destination cannot be identical.');
        }

        if (! in_array($statusCode, [301, 302, 307, 308], true)) {
            throw new InvalidArgumentException('Unsupported redirect status code.');
        }
    }
}
