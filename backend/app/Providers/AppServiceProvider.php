<?php

declare(strict_types=1);

namespace App\Providers;

use App\Infrastructure\EventBus\DatabaseEventBus;
use App\Infrastructure\EventBus\EventBus;
use App\Infrastructure\EventBus\IntegrationEventPublished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Asset\Application\Services\ResolveUserAvatar;
use Modules\Asset\Application\Services\SyncContentCommentMediaUsages;
use Modules\Asset\Application\Services\SyncContentPageMediaUsages;
use Modules\Asset\Infrastructure\Consumers\NotifyUserMediaAssetTransferredToSite;
use Modules\Asset\Integration\Contracts\ContentCommentMediaUsageManager;
use Modules\Asset\Integration\Contracts\ContentPageMediaUsageManager;
use Modules\Asset\Integration\Contracts\UserAvatarAssets;
use Modules\Content\Application\Ownership\DepartingMemberContentService;
use Modules\Content\Application\Page\ContentPageRepository;
use Modules\Content\Application\Page\ContentPageSummaryLookupService;
use Modules\Content\Infrastructure\Persistence\EloquentContentPageRepository;
use Modules\Content\Integration\Contracts\ContentPageSummaryLookup;
use Modules\Content\Integration\Contracts\DepartingMemberContent;
use Modules\Identity\Application\Authorization\AuthorizationService;
use Modules\Identity\Application\Authorization\PermissionAssignmentRepository;
use Modules\Identity\Application\User\UserIdentityLookupService;
use Modules\Identity\Domain\Authorization\PermissionReducer;
use Modules\Identity\Integration\Contracts\PermissionAuthorizer;
use Modules\Identity\Integration\Contracts\UserIdentityLookup;
use Modules\Identity\Infrastructure\Persistence\EloquentPermissionAssignmentRepository;
use Modules\MalwareScan\Domain\MalwareScanner;
use Modules\MalwareScan\Infrastructure\ClamAvUnixSocketScanner;
use Modules\MalwareScan\Infrastructure\Testing\CleanTestMalwareScanner;
use Modules\Settings\Application\Business\BusinessProfileRepository;
use Modules\Settings\Application\Geography\SiteRegionRepository;
use Modules\Settings\Application\Localization\InstallationSettingsRepository;
use Modules\Settings\Application\Measurement\MeasurementUnitProfileRepository;
use Modules\Settings\Application\Site\SiteCountryRepository;
use Modules\Settings\Application\Site\SiteDomainRepository;
use Modules\Settings\Application\Site\SiteIdentityRepository;
use Modules\Settings\Application\Site\SiteProfileRepository;
use Modules\Settings\Application\Site\SiteSeoRepository;
use Modules\Settings\Application\Site\SiteSitemapRepository;
use Modules\Settings\Application\Url\SiteUrlSettingsRepository;
use Modules\Settings\Integration\Contracts\SiteUrlSettingsLookup;
use Modules\Settings\Infrastructure\Persistence\EloquentBusinessProfileRepository;
use Modules\Settings\Infrastructure\Persistence\EloquentInstallationSettingsRepository;
use Modules\Settings\Infrastructure\Persistence\EloquentMeasurementUnitProfileRepository;
use Modules\Settings\Infrastructure\Persistence\EloquentSiteCountryRepository;
use Modules\Settings\Infrastructure\Persistence\EloquentSiteDomainRepository;
use Modules\Settings\Infrastructure\Persistence\EloquentSiteIdentityRepository;
use Modules\Settings\Infrastructure\Persistence\EloquentSiteProfileRepository;
use Modules\Settings\Infrastructure\Persistence\EloquentSiteSeoRepository;
use Modules\Settings\Infrastructure\Persistence\EloquentSiteSitemapRepository;
use Modules\Settings\Infrastructure\Persistence\EloquentSiteUrlSettingsRepository;
use Modules\Settings\Infrastructure\Persistence\JsonSiteRegionRepository;
use Modules\Url\Domain\Redirect\RedirectRepository;
use Modules\Url\Domain\ShortLink\ShortLinkRepository;
use Modules\Url\Domain\Url\UrlIdentityRepository;
use Modules\Url\Infrastructure\Consumers\SyncPublishedContentUrlIdentity;
use Modules\Url\Infrastructure\Persistence\EloquentRedirectRepository;
use Modules\Url\Infrastructure\Persistence\EloquentShortLinkRepository;
use Modules\Url\Infrastructure\Persistence\EloquentUrlIdentityRepository;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(IntegrationEventPublished::class, [SyncPublishedContentUrlIdentity::class, 'handle']);
        Event::listen(IntegrationEventPublished::class, [NotifyUserMediaAssetTransferredToSite::class, 'handle']);
        Event::listen(IntegrationEventPublished::class, ['Modules\\Automation\\Infrastructure\\Consumers\\CaptureCampaignTrigger', 'handle']);
    }

    public function register(): void
    {
        $this->app->bind(EventBus::class, DatabaseEventBus::class);
        $this->app->bind(PermissionAuthorizer::class, AuthorizationService::class);
        $this->app->bind(UserIdentityLookup::class, UserIdentityLookupService::class);
        $this->app->bind(ContentCommentMediaUsageManager::class, SyncContentCommentMediaUsages::class);
        $this->app->bind(ContentPageMediaUsageManager::class, SyncContentPageMediaUsages::class);
        $this->app->bind(UserAvatarAssets::class, ResolveUserAvatar::class);
        $this->app->bind(MalwareScanner::class, function ($app): MalwareScanner {
            return $app->environment('testing')
                ? new CleanTestMalwareScanner
                : $app->make(ClamAvUnixSocketScanner::class);
        });
        $this->app->bind(SiteRegionRepository::class, JsonSiteRegionRepository::class);
        $this->app->bind(ContentPageRepository::class, EloquentContentPageRepository::class);
        $this->app->bind(DepartingMemberContent::class, DepartingMemberContentService::class);
        $this->app->bind(ContentPageSummaryLookup::class, ContentPageSummaryLookupService::class);
        $this->app->bind(SiteProfileRepository::class, EloquentSiteProfileRepository::class);
        $this->app->bind(SiteCountryRepository::class, EloquentSiteCountryRepository::class);
        $this->app->bind(SiteDomainRepository::class, EloquentSiteDomainRepository::class);
        $this->app->bind(SiteSeoRepository::class, EloquentSiteSeoRepository::class);
        $this->app->bind(SiteSitemapRepository::class, EloquentSiteSitemapRepository::class);
        $this->app->bind(SiteIdentityRepository::class, EloquentSiteIdentityRepository::class);
        $this->app->bind(BusinessProfileRepository::class, EloquentBusinessProfileRepository::class);
        $this->app->bind(InstallationSettingsRepository::class, EloquentInstallationSettingsRepository::class);
        $this->app->bind(MeasurementUnitProfileRepository::class, EloquentMeasurementUnitProfileRepository::class);
        $this->app->singleton(PermissionReducer::class);
        $this->app->bind(PermissionAssignmentRepository::class, EloquentPermissionAssignmentRepository::class);
        $this->app->bind(UrlIdentityRepository::class, EloquentUrlIdentityRepository::class);
        $this->app->bind(RedirectRepository::class, EloquentRedirectRepository::class);
        $this->app->bind(ShortLinkRepository::class, EloquentShortLinkRepository::class);
        $this->app->bind(SiteUrlSettingsRepository::class, EloquentSiteUrlSettingsRepository::class);
        $this->app->bind(SiteUrlSettingsLookup::class, EloquentSiteUrlSettingsRepository::class);
    }
}
