<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

final class BlockSiteDuringTypeMigration
{
    public function handle(Request $request, Closure $next): Response
    {
        if (
            $request->is('up')
            || $request->is('api/v1/auth/login')
            || $request->is('api/v1/settings/site-type-migration')
            || $request->is('api/v1/settings/site-type-migration/retry')
        ) {
            return $next($request);
        }

        if (! Schema::hasTable('identity_site_type_migrations')) {
            return $next($request);
        }

        $migration = DB::table('identity_site_type_migrations')
            ->whereIn('status', ['running', 'failed'])
            ->orderByDesc('id')
            ->first();

        if ($migration === null) {
            return $next($request);
        }

        return response()->json([
            'error' => [
                'code' => 'SITE_TYPE_MIGRATION_IN_PROGRESS',
                'message' => 'The site is temporarily unavailable while its site type is being reconciled.',
                'migration_id' => (int) $migration->id,
                'status' => (string) $migration->status,
                'processed_members' => (int) $migration->processed_members,
                'total_members' => (int) $migration->total_members,
            ],
        ], 503, ['Retry-After' => '10']);
    }
}
