<?php

declare(strict_types=1);

namespace Modules\Url\Infrastructure\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class TenantId
{
    /**
     * Resolve the single site serving this request from its configured hostname.
     * Tenant selection must never come from a caller-controlled X-Tenant-ID header.
     */
    public static function fromRequest(Request $request): string
    {
        $hostname = strtolower(rtrim($request->getHost(), '.'));

        $tenantId = DB::table('tenant_site_domains')
            ->where('hostname', $hostname)
            ->value('tenant_id');

        if (! is_string($tenantId) || $tenantId === '') {
            throw new NotFoundHttpException('No site is configured for this hostname.');
        }

        return $tenantId;
    }
}
