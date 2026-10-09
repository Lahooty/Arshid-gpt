<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Jobs\ReconcileSiteTypeDowngrade;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Account\CurrentAccount;

final class SiteTypeMigrationController extends Controller
{
    public function show(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());

        abort_if($account === null, 403, 'Account access denied.');
        abort_unless(
            (int) $account->owner_user_id === (int) $request->user()->getAuthIdentifier(),
            403,
            'Only the site owner can inspect this migration.',
        );

        return response()->json([
            'migration' => DB::table('identity_site_type_migrations')
                ->where('tenant_id', (string) $account->tenant_id)
                ->orderByDesc('id')
                ->first(),
        ]);
    }

    public function retry(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());

        abort_if($account === null, 403, 'Account access denied.');
        abort_unless(
            (int) $account->owner_user_id === (int) $request->user()->getAuthIdentifier(),
            403,
            'Only the site owner can retry this migration.',
        );

        $tenantId = (string) $account->tenant_id;
        $migrationId = DB::transaction(function () use ($tenantId): int {
            abort_if(
                DB::table('identity_site_type_migrations')
                    ->where('tenant_id', $tenantId)
                    ->where('status', 'running')
                    ->exists(),
                409,
                'A site type migration is already running.',
            );

            $migration = DB::table('identity_site_type_migrations')
                ->where('tenant_id', $tenantId)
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
                    'active_lock' => $tenantId,
                    'started_at' => now(),
                    'failed_at' => null,
                    'failure_reason' => null,
                    'updated_at' => now(),
                ]);

            abort_unless($updated === 1, 409, 'The failed migration has already been claimed for recovery.');

            return (int) $migration->id;
        });

        ReconcileSiteTypeDowngrade::dispatch($migrationId);

        return response()->json([
            'migration_id' => $migrationId,
            'status' => 'running',
        ], 202);
    }
}
