<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use Illuminate\Support\Facades\DB;

final class MediaProcessingPolicyResolver
{
    /** @return array<string, mixed> */
    public function forLibrary(string $tenantId, string $library): array
    {
        abort_unless(in_array($library, ['site', 'user'], true), 404);
        $table = $library === 'site'
            ? 'site_media_processing_settings'
            : 'user_media_processing_settings';
        $row = DB::table($table)->where('tenant_id', $tenantId)->first();

        $configuration = $row === null
            ? []
            : json_decode((string) $row->configuration, true, 512, JSON_THROW_ON_ERROR);

        return MediaCropRatioPolicy::normalizeConfiguration($configuration);
    }
}
