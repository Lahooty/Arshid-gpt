<?php

declare(strict_types=1);

use App\Http\Controllers\Identity\AccountController;
use App\Http\Controllers\Identity\AuthenticationController;
use App\Http\Controllers\Identity\UserController;
use App\Http\Controllers\Settings\SiteRegionController;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;
use Modules\Settings\Domain\Site\SiteCountryCode;

Route::prefix('v1')->group(function (): void {
    Route::post('/auth/login', [AuthenticationController::class, 'login'])
        ->middleware('guest')
        ->name('auth.login');

    Route::middleware('auth')->group(function (): void {
        Route::post('/auth/logout', [AuthenticationController::class, 'logout'])
            ->name('auth.logout');

        Route::get('/user', [UserController::class, 'show'])
            ->name('user.show');

        Route::patch('/user', [UserController::class, 'update'])
            ->name('user.update');

        Route::get('/account', [AccountController::class, 'show'])
            ->name('account.show');
    });

    Route::get('/regions', [SiteRegionController::class, 'index'])
        ->name('settings.regions.index');
});
