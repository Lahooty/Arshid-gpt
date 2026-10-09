<?php

declare(strict_types=1);

namespace Modules\Identity\Domain\Authorization;

use InvalidArgumentException;

final readonly class ResponsibilityDefinition
{
    private function __construct(
        public string $code,
        public string $name,
        public ?string $description,
    ) {}

    public static function create(string $code, string $name, ?string $description = null): self
    {
        $code = strtolower(trim($code));
        $name = trim($name);
        $description = $description === null ? null : trim($description);

        if (preg_match('/^[a-z][a-z0-9_-]{1,63}$/', $code) !== 1) {
            throw new InvalidArgumentException('Responsibility code must be a stable lowercase identifier.');
        }
        if ($name === '' || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Responsibility name must contain 1 to 120 characters.');
        }
        if ($description !== null && mb_strlen($description) > 5000) {
            throw new InvalidArgumentException('Responsibility description cannot exceed 5000 characters.');
        }

        return new self($code, $name, $description === '' ? null : $description);
    }
}
