<?php

declare(strict_types=1);

namespace App\\Http\\Controllers\\Identity;

use App\\Http\\Controllers\\Controller;
use Illuminate\\Http\\JsonResponse;
use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\Auth;
use Modules\\Identity\\Application\\Authentication\\AuthenticationService;

final class AuthenticationController extends Controller
{
    public function login(Request $request, AuthenticationService $authentication): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = $authentication->authenticate(
            $credentials,
            $request->ip(),
            $request->userAgent(),
        );

        $request->session()->regenerate();

        return response()->json(['user' => $user]);
    }

    public function logout(Request $request, AuthenticationService $authentication): JsonResponse
    {
        $authentication->recordLogout(
            $request->user(),
            $request->ip(),
            $request->userAgent(),
        );

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['status' => 'ok']);
    }
}
