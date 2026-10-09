<?php

declare(strict_types=1);

use App\Http\Controllers\Business\BusinessProfileController;
use App\Http\Controllers\Identity\AccountController;
use App\Http\Controllers\Identity\AuthenticationController;
use App\Http\Controllers\Identity\OwnerPermissionController;
use App\Http\Controllers\Identity\UserController;
use App\Http\Controllers\Settings\SiteDomainController;
use App\Http\Controllers\Settings\SiteIdentityController;
use App\Http\Controllers\Settings\SiteRegionController;
use App\Http\Controllers\Settings\SiteSeoController;
use App\Http\Controllers\Settings\SiteSettingsController;
use App\Http\Controllers\Settings\SiteSitemapController;
use App\Http\Controllers\Settings\SiteUrlSettingsController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('/auth/login', [AuthenticationController::class, 'login'])->middleware('guest')->name('auth.login');

    Route::middleware('auth')->group(function (): void {
        Route::post('/auth/logout', [AuthenticationController::class, 'logout'])->name('auth.logout');
        Route::get('/user', [UserController::class, 'show'])->name('user.show');
        Route::patch('/user', [UserController::class, 'update'])->name('user.update');
        Route::patch('/identity/users/{userId}/position', [UserController::class, 'changePosition'])
            ->whereNumber('userId')->name('identity.users.position.update');
        Route::get('/account', [AccountController::class, 'show'])->name('account.show');

        Route::get('/identity/permissions/owner-only/{userId}', [OwnerPermissionController::class, 'show'])
            ->whereNumber('userId')->name('identity.permissions.owner-only.show');
        Route::put('/identity/permissions/owner-only/{userId}', [OwnerPermissionController::class, 'update'])
            ->whereNumber('userId')->name('identity.permissions.owner-only.update');

        Route::get('/business/profile', [BusinessProfileController::class, 'show'])
            ->middleware('permission:business.profile.view')->name('business.profile.show');
        Route::patch('/business/profile', [BusinessProfileController::class, 'update'])
            ->middleware('permission:business.profile.update')->name('business.profile.update');

        Route::get('/settings/site', [SiteSettingsController::class, 'show'])
            ->middleware('permission:settings.site.view')->name('settings.site.show');
        Route::patch('/settings/site', [SiteSettingsController::class, 'update'])
            ->middleware('permission:settings.site.update')->name('settings.site.update');
        Route::get('/settings/site/identity', [SiteIdentityController::class, 'show'])
            ->middleware('permission:settings.site.view')->name('settings.site.identity.show');
        Route::patch('/settings/site/identity', [SiteIdentityController::class, 'update'])
            ->middleware('permission:settings.site.update')->name('settings.site.identity.update');
        Route::get('/settings/site/domain', [SiteDomainController::class, 'show'])
            ->middleware('permission:settings.site.view')->name('settings.site.domain.show');
        Route::patch('/settings/site/domain', [SiteDomainController::class, 'update'])
            ->middleware('permission:settings.site.update')->name('settings.site.domain.update');
        Route::get('/settings/site/seo', [SiteSeoController::class, 'show'])
            ->middleware('permission:settings.site.view')->name('settings.site.seo.show');
        Route::patch('/settings/site/seo', [SiteSeoController::class, 'update'])
            ->middleware('permission:settings.site.update')->name('settings.site.seo.update');
        Route::get('/settings/site/sitemap', [SiteSitemapController::class, 'show'])
            ->middleware('permission:settings.site.view')->name('settings.site.sitemap.show');
        Route::patch('/settings/site/sitemap', [SiteSitemapController::class, 'update'])
            ->middleware('permission:settings.site.update')->name('settings.site.sitemap.update');
        Route::get('/settings/site/urls', [SiteUrlSettingsController::class, 'show'])
            ->middleware('permission:settings.site.view')->name('settings.site.urls.show');
        Route::patch('/settings/site/urls', [SiteUrlSettingsController::class, 'update'])
            ->middleware('permission:settings.site.update')->name('settings.site.urls.update');
    });

    Route::get('/regions', [SiteRegionController::class, 'index'])->name('settings.regions.index');
});
