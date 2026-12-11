<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Jobs\ReconcileSiteTypeDowngrade;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SiteTypeMigrationController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);

        return response()->json([
            'migration' => DB::table('identity_site_type_migrations')->orderByDesc('id')->first(),
        ]);
    }

    public function retry(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);

        $migrationId = DB::transaction(function (): int {
            abort_if(
                DB::table('identity_site_type_migrations')->where('status', 'running')->exists(),
                409,
                'A site type migration is already running.',
            );

            $migration = DB::table('identity_site_type_migrations')
                ->where('status', 'failed')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            abort_if($migration === null, 404, 'No failed site type migration was found.');

            $updated = DB::table('identity_site_type_migrations')
                ->where('id', $migration->id)
                ->where('status', 'failed')
                ->update([
                    'status' => 'running',
                    'active_lock' => 'site-type-change',
                    'started_at' => now(),
                    'failed_at' => null,
                    'failure_reason' => null,
                    'updated_at' => now(),
                ]);

            abort_unless($updated === 1, 409, 'The failed migration has already been claimed for recovery.');

            return (int) $migration->id;
        });

        ReconcileSiteTypeDowngrade::dispatch($migrationId);

        return response()->json(['migration_id' => $migrationId, 'status' => 'running'], 202);
    }

    private function authorizeOwner(Request $request): void
    {
        abort_unless(
            DB::table('identity_site_owner')->where('user_id', (int) $request->user()->getAuthIdentifier())->exists(),
            403,
            'Only the site owner may access this migration.',
        );
    }
}
