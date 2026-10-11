<?php

declare(strict_types=1);

namespace App\\Http\\Controllers\\Identity;

use App\\Http\\Controllers\\Controller;
use Illuminate\\Http\\JsonResponse;
use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\DB;
use Modules\\Identity\\Application\\Account\\CurrentAccount;

final class PermissionCatalogController extends Controller
{
    public function index(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return response()->json(['data' => DB::table('identity_permissions')
            ->orderBy('resource')->orderBy('action')->get(['key', 'resource', 'action'])]);
    }
}
