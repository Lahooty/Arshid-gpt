<?php

declare(strict_types=1);

use App\Http\Controllers\Asset\SiteMediaController;
use App\Http\Controllers\Asset\UserMediaController;
use App\Http\Controllers\Asset\SiteWatermarkController;
use App\Http\Controllers\Asset\UserWatermarkController;
use App\Http\Controllers\Business\BusinessProfileController;
use App\Http\Controllers\Content\ContentPageController;
use App\Http\Controllers\Identity\AccountController;
use App\Http\Controllers\Identity\AuthenticationController;
use App\Http\Controllers\Identity\OwnerPermissionController;
use App\Http\Controllers\Identity\PermissionCatalogController;
use App\Http\Controllers\Identity\ResponsibilityController;
use App\Http\Controllers\Identity\SuperAdminController;
use App\Http\Controllers\Identity\UserController;
use App\Http\Controllers\Identity\UserManagementController;
use App\Http\Controllers\Settings\SiteDomainController;
use App\Http\Controllers\Settings\SiteIdentityController;
use App\Http\Controllers\Settings\SiteRegionController;
use App\Http\Controllers\Settings\SiteSeoController;
use App\Http\Controllers\Settings\SiteSettingsController;
use App\Http\Controllers\Settings\SiteSitemapController;
use App\Http\Controllers\Settings\SiteTypeMigrationController;
use App\Http\Controllers\Settings\SiteUrlSettingsController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware('web')->group(function (): void {
    Route::post('/auth/login', [AuthenticationController::class, 'login'])->middleware('guest')->name('auth.login');

    Route::middleware('auth')->group(function (): void {

        Route::prefix('site-media')->group(function (): void {
            Route::get('/assets', [SiteMediaController::class, 'index'])->middleware('permission:site_media.assets.view')->name('site-media.assets.index');
            Route::post('/assets', [SiteMediaController::class, 'upload'])->middleware('permission:site_media.assets.create')->name('site-media.assets.store');
            Route::post('/assets/bulk', [SiteMediaController::class, 'bulk'])->middleware('permission:site_media.assets.delete')->name('site-media.assets.bulk');
            Route::get('/assets/{assetId}/usages', [SiteMediaController::class, 'usageHistory'])->whereNumber('assetId')->middleware('permission:site_media.assets.view')->name('site-media.assets.usages.index');
            Route::get('/assets/{assetId}/versions', [SiteMediaController::class, 'versions'])->whereNumber('assetId')->middleware('permission:site_media.assets.view')->name('site-media.assets.versions.index');
            Route::post('/assets/{assetId}/versions', [SiteMediaController::class, 'newVersion'])->whereNumber('assetId')->middleware('permission:site_media.assets.update')->name('site-media.assets.versions.store');
            Route::get('/assets/{assetId}/preview', [SiteMediaController::class, 'preview'])->whereNumber('assetId')->middleware('permission:site_media.assets.view')->name('site-media.assets.preview');
            Route::delete('/assets/{assetId}', [SiteMediaController::class, 'destroy'])->whereNumber('assetId')->middleware('permission:site_media.assets.delete')->name('site-media.assets.destroy');
            Route::post('/assets/{assetId}/restore', [SiteMediaController::class, 'restore'])->whereNumber('assetId')->middleware('permission:site_media.assets.restore')->name('site-media.assets.restore');
            Route::get('/folders', [SiteMediaController::class, 'folders'])->middleware('permission:site_media.folders.view')->name('site-media.folders.index');
            Route::post('/folders', [SiteMediaController::class, 'createFolder'])->middleware('permission:site_media.folders.manage')->name('site-media.folders.store');
            Route::patch('/folders/{folderId}/move', [SiteMediaController::class, 'moveFolder'])->whereNumber('folderId')->middleware('permission:site_media.folders.manage')->name('site-media.folders.move');
            Route::patch('/usages/alt', [SiteMediaController::class, 'updateUsageAlt'])->middleware('permission:site_media.assets.update')->name('site-media.usages.alt.update');
            Route::get('/watermarks', [SiteWatermarkController::class, 'index'])->middleware('permission:site_media.watermarks.view')->name('site-media.watermarks.index');
            Route::post('/watermarks/preview', [SiteWatermarkController::class, 'preview'])->middleware('permission:site_media.watermarks.manage')->name('site-media.watermarks.preview');
            Route::post('/watermarks', [SiteWatermarkController::class, 'store'])->middleware('permission:site_media.watermarks.manage')->name('site-media.watermarks.store');
            Route::patch('/watermarks/{presetId}', [SiteWatermarkController::class, 'update'])->whereNumber('presetId')->middleware('permission:site_media.watermarks.manage')->name('site-media.watermarks.update');
            Route::delete('/watermarks/{presetId}', [SiteWatermarkController::class, 'destroy'])->whereNumber('presetId')->middleware('permission:site_media.watermarks.manage')->name('site-media.watermarks.destroy');
        });

        Route::prefix('user-media')->group(function (): void {
            Route::get('/assets/{assetId}/versions', [UserMediaController::class, 'versions'])->whereNumber('assetId')->middleware('permission:user_media.assets.view')->name('user-media.assets.versions.index');
            Route::post('/assets/{assetId}/versions', [UserMediaController::class, 'newVersion'])->whereNumber('assetId')->middleware('permission:user_media.assets.update')->name('user-media.assets.versions.store');
            Route::get('/assets', [UserMediaController::class, 'index'])->middleware('permission:user_media.assets.view')->name('user-media.assets.index');
            Route::post('/assets', [UserMediaController::class, 'upload'])->middleware('permission:user_media.assets.create')->name('user-media.assets.store');
            Route::post('/assets/bulk', [UserMediaController::class, 'bulk'])->middleware('permission:user_media.assets.delete')->name('user-media.assets.bulk');
            Route::get('/assets/{assetId}/preview', [UserMediaController::class, 'preview'])->whereNumber('assetId')->middleware('permission:user_media.assets.view')->name('user-media.assets.preview');
            Route::delete('/assets/{assetId}', [UserMediaController::class, 'destroy'])->whereNumber('assetId')->middleware('permission:user_media.assets.delete')->name('user-media.assets.destroy');
            Route::post('/assets/{assetId}/restore', [UserMediaController::class, 'restore'])->whereNumber('assetId')->middleware('permission:user_media.assets.restore')->name('user-media.assets.restore');
            Route::get('/folders', [UserMediaController::class, 'folders'])->middleware('permission:user_media.folders.view')->name('user-media.folders.index');
            Route::post('/folders', [UserMediaController::class, 'createFolder'])->middleware('permission:user_media.folders.manage')->name('user-media.folders.store');
            Route::patch('/folders/{folderId}/move', [UserMediaController::class, 'moveFolder'])->whereNumber('folderId')->middleware('permission:user_media.folders.manage')->name('user-media.folders.move');
            Route::get('/watermarks', [UserWatermarkController::class, 'index'])->middleware('permission:user_media.watermarks.view')->name('user-media.watermarks.index');
            Route::post('/watermarks/preview', [UserWatermarkController::class, 'preview'])->middleware('permission:user_media.watermarks.manage')->name('user-media.watermarks.preview');
            Route::post('/watermarks', [UserWatermarkController::class, 'store'])->middleware('permission:user_media.watermarks.manage')->name('user-media.watermarks.store');
            Route::patch('/watermarks/{presetId}', [UserWatermarkController::class, 'update'])->whereNumber('presetId')->middleware('permission:user_media.watermarks.manage')->name('user-media.watermarks.update');
            Route::delete('/watermarks/{presetId}', [UserWatermarkController::class, 'destroy'])->whereNumber('presetId')->middleware('permission:user_media.watermarks.manage')->name('user-media.watermarks.destroy');
        });

        Route::get('/settings/site-type-migration', [SiteTypeMigrationController::class, 'show'])->name('settings.site-type-migration.show');
        Route::post('/settings/site-type-migration/retry', [SiteTypeMigrationController::class, 'retry'])->name('settings.site-type-migration.retry');
        Route::post('/auth/logout', [AuthenticationController::class, 'logout'])->name('auth.logout');
        Route::get('/user', [UserController::class, 'show'])->name('user.show');
        Route::patch('/user', [UserController::class, 'update'])->name('user.update');
        Route::patch('/user/profile-media/{kind}', [UserController::class, 'updateProfileMedia'])->whereIn('kind', ['avatar', 'cover'])->name('user.profile-media.update');
        Route::get('/user/password-policy', [UserController::class, 'passwordPolicy'])->name('user.password-policy.show');
        Route::patch('/user/password', [UserController::class, 'changePassword'])->middleware('throttle:6,1')->name('user.password.update');
        Route::get('/identity/users', [UserController::class, 'index'])
            ->middleware('permission:identity.members.view')->name('identity.users.index');
        Route::patch('/identity/users/{userId}/group', [UserController::class, 'changeGroup'])
            ->whereNumber('userId')->name('identity.users.group.update');
        Route::get('/account', [AccountController::class, 'show'])->name('account.show');

        Route::get('/identity/permissions', [PermissionCatalogController::class, 'index'])
            ->middleware('permission:identity.roles.view')->name('identity.permissions.index');
        Route::get('/identity/roles', [UserManagementController::class, 'roles'])
            ->middleware('permission:identity.roles.view')->name('identity.roles.index');
        Route::post('/identity/roles', [UserManagementController::class, 'createRole'])
            ->middleware('permission:identity.roles.manage')->name('identity.roles.store');
        Route::patch('/identity/roles/{roleId}', [UserManagementController::class, 'updateRole'])
            ->whereNumber('roleId')->middleware('permission:identity.roles.manage')->name('identity.roles.update');
        Route::get('/identity/groups', [UserManagementController::class, 'groups'])
            ->middleware('permission:identity.groups.view')->name('identity.groups.index');
        Route::post('/identity/groups', [UserManagementController::class, 'createGroup'])
            ->middleware('permission:identity.groups.manage')->name('identity.groups.store');
        Route::post('/identity/groups/{groupId}/members', [UserManagementController::class, 'assignGroupMember'])
            ->whereNumber('groupId')->middleware('permission:identity.groups.manage')->name('identity.groups.members.store');
        Route::delete('/identity/groups/{groupId}/members/{userId}', [UserManagementController::class, 'removeGroupMember'])
            ->whereNumber('groupId')->whereNumber('userId')->middleware('permission:identity.groups.manage')->name('identity.groups.members.destroy');
        Route::get('/identity/invitations', [UserManagementController::class, 'invitations'])
            ->middleware('permission:identity.invitations.view')->name('identity.invitations.index');
        Route::post('/identity/invitations', [UserManagementController::class, 'createInvitation'])
            ->middleware('permission:identity.members.create')->name('identity.invitations.store');
        Route::delete('/identity/invitations/{invitationId}', [UserManagementController::class, 'revokeInvitation'])
            ->whereNumber('invitationId')->middleware('permission:identity.invitations.manage')->name('identity.invitations.destroy');
        Route::get('/identity/activity', [UserManagementController::class, 'activity'])
            ->middleware('permission:identity.activity.view')->name('identity.activity.index');
        Route::get('/identity/settings', [UserManagementController::class, 'settings'])
            ->middleware('permission:identity.settings.view')->name('identity.settings.index');
        Route::patch('/identity/settings', [UserManagementController::class, 'updateSettings'])
            ->middleware('permission:identity.settings.manage')->name('identity.settings.update');

        Route::get('/identity/responsibilities', [ResponsibilityController::class, 'index'])
            ->middleware('permission:identity.responsibilities.view')->name('identity.responsibilities.index');
        Route::post('/identity/responsibilities', [ResponsibilityController::class, 'store'])
            ->middleware('permission:identity.responsibilities.manage')->name('identity.responsibilities.store');
        Route::get('/identity/responsibility-templates', [ResponsibilityController::class, 'templates'])
            ->middleware('permission:identity.responsibilities.view')->name('identity.responsibility-templates.index');
        Route::post('/identity/responsibility-templates/{templateCode}', [ResponsibilityController::class, 'storeTemplate'])
            ->where('templateCode', '[a-z][a-z0-9-]{1,63}')
            ->middleware('permission:identity.responsibilities.manage')->name('identity.responsibility-templates.store');
        Route::get('/identity/responsibility-audit-events', [ResponsibilityController::class, 'audit'])
            ->middleware('permission:identity.responsibilities.view')->name('identity.responsibility-audit-events.index');
        Route::post('/identity/users/{userId}/responsibilities', [ResponsibilityController::class, 'assign'])
            ->whereNumber('userId')->middleware('permission:identity.responsibilities.assign')->name('identity.users.responsibilities.assign');
        Route::post('/identity/responsibility-assignments/{assignmentId}/approve', [ResponsibilityController::class, 'approve'])
            ->whereNumber('assignmentId')->middleware('permission:identity.responsibilities.approve')->name('identity.responsibility-assignments.approve');
        Route::post('/identity/responsibility-assignments/{assignmentId}/reject', [ResponsibilityController::class, 'reject'])
            ->whereNumber('assignmentId')->middleware('permission:identity.responsibilities.approve')->name('identity.responsibility-assignments.reject');
        Route::delete('/identity/responsibility-assignments/{assignmentId}', [ResponsibilityController::class, 'revoke'])
            ->whereNumber('assignmentId')->middleware('permission:identity.responsibilities.assign')->name('identity.responsibility-assignments.revoke');

        Route::get('/identity/super-admins', [SuperAdminController::class, 'index'])
            ->middleware('permission:identity.responsibilities.view')->name('identity.super-admins.index');
        Route::post('/identity/super-admins/{userId}', [SuperAdminController::class, 'store'])
            ->whereNumber('userId')->name('identity.super-admins.store');
        Route::delete('/identity/super-admins/{userId}', [SuperAdminController::class, 'destroy'])
            ->whereNumber('userId')->name('identity.super-admins.destroy');

        Route::get('/identity/permissions/owner-only/{userId}', [OwnerPermissionController::class, 'show'])
            ->whereNumber('userId')->name('identity.permissions.owner-only.show');
        Route::put('/identity/permissions/owner-only/{userId}', [OwnerPermissionController::class, 'update'])
            ->whereNumber('userId')->name('identity.permissions.owner-only.update');


        Route::get('/content/pages', [ContentPageController::class, 'index'])->middleware('permission:content.pages.view')->name('content.pages.index');
        Route::post('/content/pages', [ContentPageController::class, 'store'])->middleware('permission:content.pages.create')->name('content.pages.store');
        Route::get('/content/pages/{pageId}', [ContentPageController::class, 'show'])->whereNumber('pageId')->middleware('permission:content.pages.view')->name('content.pages.show');
        Route::patch('/content/pages/{pageId}', [ContentPageController::class, 'update'])->whereNumber('pageId')->middleware('permission:content.pages.update')->name('content.pages.update');
        Route::delete('/content/pages/{pageId}', [ContentPageController::class, 'destroy'])->whereNumber('pageId')->middleware('permission:content.pages.delete')->name('content.pages.destroy');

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
