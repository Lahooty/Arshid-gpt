<?php

declare(strict_types=1);

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Identity\Application\Account\CurrentAccount;

final class AccountController extends Controller
{
    public function show(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());

        abort_if($account === null, 404, 'Account not found.');

        return response()->json([
            'account' => $account,
            'is_owner' => (int) $account->owner_user_id === (int) $request->user()->getAuthIdentifier(),
        ]);
    }
}
