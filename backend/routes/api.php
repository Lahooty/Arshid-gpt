<?php

declare(strict_types=1);

use App\Http\Controllers\Asset\MediaImageOperationsController;
use App\Http\Controllers\Asset\MediaLibraryController;
use App\Http\Controllers\Asset\MediaVideoOperationsController;
use App\Http\Controllers\Asset\MediaWatermarkPresetController;
use App\Http\Controllers\Automation\AutomationCampaignController;
use App\Http\Controllers\Business\BusinessProfileController;
use App\Http\Controllers\Content\ContentPageController;
use App\Http\Controllers\Content\ContentCommentController;
use App\Http\Controllers\Identity\AccountController;
use App\Http\Controllers\Identity\AuthenticationController;
use App\Http\Controllers\Identity\OtpGatewayController;
use App\Http\Controllers\Identity\OwnerPermissionController;
use App\Http\Controllers\Identity\PermissionCatalogController;
use App\Http\Controllers\Identity\ResponsibilityController;
use App\Http\Controllers\Identity\SuperAdminController;
use App\Http\Controllers\Identity\UserController;
use App\Http\Controllers\Identity\UserManagementController;
use App\Http\Controllers\Integration\ManualReplicationController;
use App\Http\Controllers\Integration\ProcessingPolicyController;
use App\Http\Controllers\Settings\SiteDomainController;
use App\Http\Controllers\Settings\SiteIdentityController;
use App\Http\Controllers\Settings\SiteMediaProcessingSettingsController;
use App\Http\Controllers\Settings\SiteRegionController;
use App\Http\Controllers\Settings\SiteSeoController;
use App\Http\Controllers\Settings\SiteSettingsController;
use App\Http\Controllers\Settings\SiteSitemapController;
use App\Http\Controllers\Settings\SiteTypeMigrationController;
use App\Http\Controllers\Settings\SiteUrlSettingsController;
use App\Http\Middleware\MediaErrorEnvelope;
use App\Http\Middleware\RejectFilledHoneypot;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware('web')->group(function (): void {
    Route::post('/auth/login', [AuthenticationController::class, 'login'])->middleware(['guest', RejectFilledHoneypot::class])->name('auth.login');
    Route::post('/identity/invitations/accept', [UserManagementController::class, 'acceptInvitation'])->middleware(['guest', RejectFilledHoneypot::class])->name('identity.invitations.accept');
    Route::get('/public/media/{assetId}', [MediaLibraryController::class, 'publicDownload'])
        ->whereNumber('assetId')->middleware('throttle:120,1')->name('public.media.show');

    Route::middleware('auth')->group(function (): void {
        Route::get('/settings/media', [SiteMediaProcessingSettingsController::class, 'show'])
            ->middleware('permission:settings.site.view')->name('settings.media.show');
        Route::put('/settings/media', [SiteMediaProcessingSettingsController::class, 'update'])
            ->middleware('permission:settings.site.update')->name('settings.media.update');
        Route::get('/settings/site-type-migration', [SiteTypeMigrationController::class, 'show'])->name('settings.site-type-migration.show');
        Route::post('/settings/site-type-migration/retry', [SiteTypeMigrationController::class, 'retry'])->name('settings.site-type-migration.retry');
        Route::post('/auth/logout', [AuthenticationController::class, 'logout'])->name('auth.logout');
        Route::get('/user', [UserController::class, 'show'])->name('user.show');
        Route::get('/user/avatar', [UserController::class, 'profileAvatar'])->name('user.avatar.show');
        Route::patch('/user', [UserController::class, 'update'])->name('user.update');
        Route::get('/user/password-policy', [UserController::class, 'passwordPolicy'])->name('user.password-policy.show');
        Route::patch('/user/password', [UserController::class, 'changePassword'])->middleware('throttle:6,1')->name('user.password.update');
        Route::get('/identity/users', [UserController::class, 'index'])
            ->middleware('permission:identity.members.view')->name('identity.users.index');
        Route::get('/identity/users/by-username/{username}', [UserController::class, 'memberProfile'])
            ->where('username', '[A-Za-z0-9._-]+')->middleware('permission:identity.members.view')->name('identity.users.show');
        Route::get('/identity/users/{userId}/avatar', [UserController::class, 'directoryAvatar'])
            ->whereNumber('userId')->middleware('permission:identity.members.view')->name('identity.users.avatar');
        Route::get('/identity/users/{userId}/avatar-options', [UserManagementController::class, 'avatarOptions'])
            ->whereNumber('userId')->middleware('permission:identity.members.manage')->name('identity.users.avatar-options');
        Route::get('/identity/users/{userId}/avatar-options/{assetId}', [UserManagementController::class, 'avatarOptionPreview'])
            ->whereNumber('userId')->whereNumber('assetId')
            ->middleware('permission:identity.members.manage')->name('identity.users.avatar-options.preview');
        Route::patch('/identity/users/{userId}/role', [UserManagementController::class, 'replaceMemberRole'])
            ->whereNumber('userId')->middleware('permission:identity.members.manage')->name('identity.users.role.update');
        Route::patch('/identity/users/{userId}/status', [UserManagementController::class, 'changeMemberStatus'])
            ->whereNumber('userId')->middleware('permission:identity.members.manage')->name('identity.users.status.update');
        Route::post('/identity/users/{userId}/deletion-preview', [UserManagementController::class, 'deletionPreview'])
            ->whereNumber('userId')->middleware('permission:identity.members.delete')->name('identity.users.deletion-preview');
        Route::delete('/identity/users/{userId}', [UserManagementController::class, 'deleteMember'])
            ->whereNumber('userId')->middleware('permission:identity.members.delete')->name('identity.users.destroy');
        Route::patch('/identity/users/{userId}', [UserManagementController::class, 'updateMemberProfile'])
            ->whereNumber('userId')->middleware('permission:identity.members.manage')->name('identity.users.profile.update');
        Route::patch('/identity/users/{userId}/group', [UserController::class, 'changeGroup'])
            ->whereNumber('userId')->name('identity.users.group.update');
        Route::get('/account', [AccountController::class, 'show'])->name('account.show');

        Route::get('/integrations/processing-policies', [ProcessingPolicyController::class, 'index'])
            ->middleware('permission:integrations.policies.view')->name('integrations.processing-policies.index');
        Route::patch('/integrations/processing-policies/replication', [ProcessingPolicyController::class, 'updateReplication'])
            ->middleware('permission:integrations.policies.manage')->name('integrations.processing-policies.replication.update');
        Route::patch('/integrations/processing-policies/notifications', [ProcessingPolicyController::class, 'updateNotifications'])
            ->middleware('permission:integrations.policies.manage')->name('integrations.processing-policies.notifications.update');

        Route::get('/integrations/replication/status', [ManualReplicationController::class, 'status'])
            ->middleware('permission:integrations.replication.sync')->name('integrations.replication.status');
        Route::post('/integrations/replication/sync-now', [ManualReplicationController::class, 'syncNow'])
            ->middleware('permission:integrations.replication.sync')->name('integrations.replication.sync-now');
        Route::post('/integrations/replication/failed/{deliveryId}/retry', [ManualReplicationController::class, 'retryFailed'])
            ->whereUuid('deliveryId')->middleware('permission:integrations.replication.sync')->name('integrations.replication.failed.retry');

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
        Route::get('/identity/otp-gateways', [OtpGatewayController::class, 'index'])
            ->middleware('permission:identity.settings.view')->name('identity.otp-gateways.index');
        Route::post('/identity/otp-gateways', [OtpGatewayController::class, 'store'])
            ->middleware('permission:identity.settings.manage')->name('identity.otp-gateways.store');
        Route::patch('/identity/otp-gateways/{gatewayId}', [OtpGatewayController::class, 'update'])
            ->whereUuid('gatewayId')->middleware('permission:identity.settings.manage')->name('identity.otp-gateways.update');

        Route::get('/automation/campaigns', [AutomationCampaignController::class, 'index'])->name('automation.campaigns.index');
        Route::post('/automation/campaigns', [AutomationCampaignController::class, 'store'])->name('automation.campaigns.store');
        Route::patch('/automation/campaigns/{campaignId}', [AutomationCampaignController::class, 'update'])->whereUuid('campaignId')->name('automation.campaigns.update');
        Route::post('/automation/campaigns/{campaignId}/activate', [AutomationCampaignController::class, 'activate'])->whereUuid('campaignId')->name('automation.campaigns.activate');
        Route::post('/automation/campaigns/{campaignId}/pause', [AutomationCampaignController::class, 'pause'])->whereUuid('campaignId')->name('automation.campaigns.pause');
        Route::post('/automation/campaigns/{campaignId}/archive', [AutomationCampaignController::class, 'archive'])->whereUuid('campaignId')->name('automation.campaigns.archive');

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

        Route::get('/content/pages/{pageId}/comments', [ContentCommentController::class, 'index'])->whereNumber('pageId')->middleware('permission:content.comments.view')->name('content.comments.index');
        Route::post('/content/pages/{pageId}/comments', [ContentCommentController::class, 'store'])->whereNumber('pageId')->middleware(['permission:content.comments.create', 'throttle:20,1'])->name('content.comments.store');
        Route::patch('/content/comments/{commentId}', [ContentCommentController::class, 'update'])->whereNumber('commentId')->middleware(['permission:content.comments.update', 'throttle:20,1'])->name('content.comments.update');
        Route::post('/content/comments/{commentId}/review', [ContentCommentController::class, 'review'])->whereNumber('commentId')->middleware('permission:content.comments.review')->name('content.comments.review');
        Route::get('/content/comments/{commentId}/moderation-history', [ContentCommentController::class, 'history'])->whereNumber('commentId')->middleware('permission:content.comments.view')->name('content.comments.history');
        Route::delete('/content/comments/{commentId}', [ContentCommentController::class, 'destroy'])->whereNumber('commentId')->middleware('permission:content.comments.delete')->name('content.comments.destroy');
        Route::get('/content/pages', [ContentPageController::class, 'index'])->middleware('permission:content.pages.view')->name('content.pages.index');
        Route::post('/content/pages', [ContentPageController::class, 'store'])->middleware('permission:content.pages.create')->name('content.pages.store');
        Route::get('/content/pages/{pageId}', [ContentPageController::class, 'show'])->whereNumber('pageId')->middleware('permission:content.pages.view')->name('content.pages.show');
        Route::patch('/content/pages/{pageId}', [ContentPageController::class, 'update'])->whereNumber('pageId')->middleware('permission:content.pages.update')->name('content.pages.update');
        Route::post('/content/pages/{pageId}/submit', [ContentPageController::class, 'submit'])->whereNumber('pageId')->middleware('permission:content.pages.submit')->name('content.pages.submit');
        Route::post('/content/pages/{pageId}/review', [ContentPageController::class, 'review'])->whereNumber('pageId')->middleware('permission:content.pages.review')->name('content.pages.review');
        Route::get('/content/pages/{pageId}/moderation-history', [ContentPageController::class, 'moderationHistory'])->whereNumber('pageId')->middleware('permission:content.pages.view')->name('content.pages.moderation-history');
        Route::get('/content/pages/{pageId}/ownership-history', [ContentPageController::class, 'ownershipHistory'])->whereNumber('pageId')->middleware('permission:content.pages.view')->name('content.pages.ownership-history');
        Route::post('/content/pages/{pageId}/ownership', [ContentPageController::class, 'transferOwnership'])->whereNumber('pageId')->middleware('permission:content.pages.ownership.transfer')->name('content.pages.ownership.transfer');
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

        Route::prefix('media/{library}')
            ->where(['library' => 'site|user'])
            ->middleware(MediaErrorEnvelope::class)
            ->group(function (): void {
                Route::get('/processing-policy', [SiteMediaProcessingSettingsController::class, 'show'])
                    ->middleware('media_permission:assets.view')->name('media.processing-policy.show');
                Route::get('/owners', [MediaLibraryController::class, 'siteMediaOwners'])
                    ->middleware('media_permission:assets.view')->name('media.site.owners.index');
                Route::get('/admin/owners', [MediaLibraryController::class, 'adminUserMediaOwners'])
                    ->middleware('media_permission:assets.view_all')->name('media.user-assets.admin.owners');
                Route::get('/admin/assets/{assetId}', [MediaLibraryController::class, 'adminUserMediaShow'])
                    ->whereNumber('assetId')->middleware('media_permission:assets.view_all')->name('media.user-assets.admin.show');
                Route::get('/admin/assets', [MediaLibraryController::class, 'adminUserMediaIndex'])
                    ->middleware('media_permission:assets.view_all')->name('media.user-assets.admin.index');
                Route::get('/assets', [MediaLibraryController::class, 'index'])
                    ->middleware('media_permission:assets.view')->name('media.assets.index');
                Route::post('/assets', [MediaLibraryController::class, 'upload'])
                    ->middleware(['media_permission:assets.create', 'throttle:30,1'])->name('media.assets.store');
                Route::post('/assets/bulk-delete', [MediaLibraryController::class, 'bulkDelete'])->middleware('media_permission:assets.delete')->name('media.assets.bulk-delete');
                Route::post('/assets/bulk-restore', [MediaLibraryController::class, 'bulkRestore'])->middleware('media_permission:assets.restore')->name('media.assets.bulk-restore');
                Route::post('/assets/bulk-purge', [MediaLibraryController::class, 'bulkPurge'])->middleware('media_permission:assets.purge')->name('media.assets.bulk-purge');
                Route::post('/assets/bulk-move', [MediaLibraryController::class, 'bulkMove'])->middleware('media_permission:assets.update')->name('media.assets.bulk-move');
                Route::post('/assets/bulk-transfer-to-site', [MediaLibraryController::class, 'bulkTransferToSite'])->middleware('media_permission:assets.manage')->name('media.assets.bulk-transfer-to-site');
                Route::post('/assets/bulk-transfer-to-user', [MediaLibraryController::class, 'bulkTransferToUser'])->middleware('media_permission:assets.manage')->name('media.assets.bulk-transfer-to-user');
                Route::get('/assets/{assetId}/versions', [MediaLibraryController::class, 'versionHistory'])
                    ->whereNumber('assetId')->middleware('media_permission:assets.view')->name('media.assets.versions.index');
                Route::post('/assets/{assetId}/versions', [MediaLibraryController::class, 'replaceVersion'])
                    ->whereNumber('assetId')->middleware('media_permission:assets.update')->name('media.assets.versions.store');
                Route::post('/assets/{assetId}/versions/{versionId}/restore', [MediaLibraryController::class, 'restoreVersion'])
                    ->whereNumber('assetId')->whereNumber('versionId')->middleware('media_permission:assets.update')->name('media.assets.versions.restore');
                Route::delete('/assets/{assetId}/versions/{versionId}', [MediaLibraryController::class, 'deleteVersion'])
                    ->whereNumber('assetId')->whereNumber('versionId')->middleware('media_permission:assets.versions.delete')->name('media.assets.versions.destroy');
                Route::post('/assets/{assetId}/crop', [MediaImageOperationsController::class, 'crop'])
                    ->whereNumber('assetId')->middleware('media_permission:assets.update')->name('media.assets.crop');
                Route::post('/assets/{assetId}/video-crop', [MediaVideoOperationsController::class, 'crop'])
                    ->whereNumber('assetId')->middleware('media_permission:assets.update')->name('media.assets.video-crop');
                Route::post('/assets/{assetId}/video-watermark', [MediaVideoOperationsController::class, 'watermark'])
                    ->whereNumber('assetId')->middleware('media_permission:assets.update')->name('media.assets.video-watermark');
                Route::post('/assets/{assetId}/watermark', [MediaImageOperationsController::class, 'watermark'])
                    ->whereNumber('assetId')->middleware('media_permission:assets.update')->name('media.assets.watermark');
                Route::post('/watermark-preview', [MediaWatermarkPresetController::class, 'preview'])
                    ->middleware('media_permission:watermarks.view')->name('media.watermark-preview');
                Route::get('/watermark-presets', [MediaWatermarkPresetController::class, 'index'])
                    ->middleware('media_permission:watermarks.view')->name('media.watermark-presets.index');
                Route::post('/watermark-presets', [MediaWatermarkPresetController::class, 'store'])
                    ->middleware('media_permission:watermarks.manage')->name('media.watermark-presets.store');
                Route::patch('/watermark-presets/{presetId}', [MediaWatermarkPresetController::class, 'update'])
                    ->whereNumber('presetId')->middleware('media_permission:watermarks.manage')->name('media.watermark-presets.update');
                Route::delete('/watermark-presets/{presetId}', [MediaWatermarkPresetController::class, 'destroy'])
                    ->whereNumber('presetId')->middleware('media_permission:watermarks.manage')->name('media.watermark-presets.destroy');
                Route::post('/assets/{assetId}/transfer-to-user', [MediaLibraryController::class, 'transferToUser'])
                    ->whereNumber('assetId')->middleware('media_permission:assets.manage')->name('media.assets.transfer-to-user');
                Route::post('/assets/{assetId}/transfer-to-site', [MediaLibraryController::class, 'transferToSite'])
                    ->whereNumber('assetId')->middleware('media_permission:assets.manage')->name('media.assets.transfer-to-site');
                Route::get('/assets/{assetId}/usages', [MediaLibraryController::class, 'usageHistory'])
                    ->whereNumber('assetId')->middleware('media_permission:assets.view')->name('media.assets.usages.index');
                Route::post('/assets/{assetId}/usages/alt', [MediaLibraryController::class, 'saveUsageAlt'])
                    ->whereNumber('assetId')->middleware('media_permission:assets.update')->name('media.assets.usages.alt');
                Route::get('/assets/{assetId}/download', [MediaLibraryController::class, 'download'])
                    ->whereNumber('assetId')->middleware('media_permission:assets.view')->name('media.assets.download');
                Route::patch('/assets/{assetId}', [MediaLibraryController::class, 'update'])
                    ->whereNumber('assetId')->middleware('media_permission:assets.update')->name('media.assets.update');
                Route::delete('/assets/{assetId}', [MediaLibraryController::class, 'destroy'])
                    ->whereNumber('assetId')->middleware('media_permission:assets.delete')->name('media.assets.destroy');
                Route::post('/assets/{assetId}/restore', [MediaLibraryController::class, 'restore'])
                    ->whereNumber('assetId')->middleware('media_permission:assets.restore')->name('media.assets.restore');
                Route::delete('/assets/{assetId}/purge', [MediaLibraryController::class, 'purge'])
                    ->whereNumber('assetId')->middleware('media_permission:assets.purge')->name('media.assets.purge');
                Route::get('/folders', [MediaLibraryController::class, 'folders'])
                    ->middleware('media_permission:folders.view')->name('media.folders.index');
                Route::post('/folders', [MediaLibraryController::class, 'createFolder'])
                    ->middleware('media_permission:folders.manage')->name('media.folders.store');
                Route::delete('/folders/{folderId}', [MediaLibraryController::class, 'deleteFolder'])
                    ->whereNumber('folderId')->middleware('media_permission:folders.manage')->name('media.folders.destroy');
                Route::get('/settings', [MediaLibraryController::class, 'settings'])
                    ->middleware('media_permission:assets.view')->name('media.settings.show');
                Route::patch('/settings', [MediaLibraryController::class, 'updateSettings'])
                    ->middleware('media_permission:assets.manage')->name('media.settings.update');
            });
    });

    Route::get('/regions', [SiteRegionController::class, 'index'])->name('settings.regions.index');
});
