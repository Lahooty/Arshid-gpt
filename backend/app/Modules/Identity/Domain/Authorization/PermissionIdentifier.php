<?php

namespace Modules\Identity\Domain\Authorization;

use InvalidArgumentException;

final readonly class PermissionIdentifier
{
    public function __construct(
        public string $resource,
        public string $action,
    ) {
        if (
            $resource === ''
            || $action === ''
            || str_contains($resource, ' ')
            || str_contains($action, ' ')
        ) {
            throw new InvalidArgumentException(
                'Permission resource and action must be non-empty identifiers.',
            );
        }
    }

    public static function fromKey(string $key): self
    {
        [$resource, $action] = array_pad(explode('.', $key, 2), 2, '');

        return new self($resource, $action);
    }

    public function key(): string
    {
        return $this->resource . '.' . $this->action;
    }
}
