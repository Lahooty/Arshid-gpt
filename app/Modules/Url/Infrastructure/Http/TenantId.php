<?php

declare(strict_types=1);

namespace Modules\Url\Infrastructure\Http;

use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class TenantId
{
    public static function fromRequest(Request $request): string
    {
        $tenantId = trim((string) $request->header('X-Tenant-ID'));

        if ($tenantId === '') {
            throw new BadRequestHttpException(
                'X-Tenant-ID header is required for tenant-scoped URL resolution.',
            );
        }

        return $tenantId;
    }
}
