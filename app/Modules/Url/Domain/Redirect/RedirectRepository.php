<?php

declare(strict_types=1);

namespace Modules\Url\Domain\Redirect;

interface RedirectRepository
{
    public function save(Redirect $redirect): void;

    public function findBySourcePath(string $tenantId, string $sourcePath): ?Redirect;
}
