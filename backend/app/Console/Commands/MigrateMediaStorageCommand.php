<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Asset\Application\Services\MigrateMediaStoragePaths;

final class MigrateMediaStorageCommand extends Command
{
    protected $signature = 'media:storage-migrate
        {--library=all : site, user, or all}
        {--batch=100 : Number of assets per database batch}
        {--after-id=0 : Resume after this asset ID}
        {--target-disk=media_private : Destination filesystem disk}
        {--apply : Copy files and update database references; otherwise perform a dry run}';

    protected $description = 'Migrate Site and User Media files to canonical storage paths with checksum verification.';

    public function handle(MigrateMediaStoragePaths $migrator): int
    {
        $selection = (string) $this->option('library');
        $batch = filter_var($this->option('batch'), FILTER_VALIDATE_INT);
        $afterId = filter_var($this->option('after-id'), FILTER_VALIDATE_INT);
        $targetDisk = trim((string) $this->option('target-disk'));

        if (! in_array($selection, ['all', 'site', 'user'], true)
            || ! is_int($batch) || $batch < 1 || $batch > 1000
            || ! is_int($afterId) || $afterId < 0
            || $targetDisk === '') {
            $this->error('Invalid options. Check library, batch, after-id, and target-disk.');

            return self::INVALID;
        }

        $apply = (bool) $this->option('apply');
        $libraries = $selection === 'all' ? ['site', 'user'] : [$selection];
        $totals = ['migrated' => 0, 'skipped' => 0, 'failed' => 0];
        $lastIds = [];

        foreach ($libraries as $library) {
            $table = $library === 'site' ? 'site_media_assets' : 'user_media_assets';
            $this->info(strtoupper($library).' library: '.($apply ? 'APPLY' : 'DRY RUN'));
            $lastId = $afterId;

            DB::table($table)
                ->where('id', '>', $afterId)
                ->orderBy('id')
                ->chunkById($batch, function ($assets) use ($migrator, $library, $apply, $targetDisk, &$totals, &$lastId): void {

                    foreach ($assets as $asset) {
                        $lastId = (int) $asset->id;
                        $result = $migrator->migrateAsset($library, $asset, $apply, $targetDisk);

                        foreach (['migrated', 'skipped', 'failed'] as $key) {
                            $totals[$key] += $result[$key];
                        }

                        foreach ($result['errors'] as $error) {
                            $this->error(sprintf('%s #%d: %s', $error['table'], $error['id'], $error['error']));
                        }
                        $this->line(sprintf(
                            'Asset #%d: migrated=%d skipped=%d failed=%d',
                            $asset->id,
                            $result['migrated'],
                            $result['skipped'],
                            $result['failed'],
                        ));
                        $this->line(sprintf('Resume checkpoint (%s): --after-id=%d', $library, $lastId));
                    }
                }, 'id');

            $lastIds[$library] = $lastId;
        }

        $this->newLine();
        $this->table(['Result', 'Count'], [
            ['Verified / migrated records', $totals['migrated']],
            ['Already canonical records', $totals['skipped']],
            ['Failed records', $totals['failed']],
        ]);

        foreach ($lastIds as $library => $lastId) {
            $this->line(sprintf('Resume checkpoint (%s): --after-id=%d', $library, $lastId));
        }
        $this->warn('Source files are never deleted by this command. Run separate reference verification and confirm backups before cleanup.');

        return $totals['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
