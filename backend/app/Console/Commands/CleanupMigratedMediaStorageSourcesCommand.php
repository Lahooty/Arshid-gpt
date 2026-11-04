<?php

declare(strict_types=1);

namespace App\\Console\\Commands;

use Illuminate\\Console\\Command;
use Modules\\Asset\\Application\\Services\\CleanupMigratedMediaStorageSources;
use RuntimeException;

final class CleanupMigratedMediaStorageSourcesCommand extends Command
{
    protected $signature = 'media:storage-cleanup
        {--library=all : site, user, or all}
        {--batch=100 : Number of migration audit records per batch}
        {--apply : Delete verified old source objects; otherwise perform a dry run}
        {--confirm-source-cleanup : Explicitly authorize deletion of old source objects}
        {--backup-verified : Confirm that a restorable backup of source storage exists}
        {--maintenance-confirmed : Confirm that application writes are paused during cleanup}';

    protected $description = 'Safely clean migrated media source objects after checksum and database-reference verification.';

    public function handle(CleanupMigratedMediaStorageSources $cleanup): int
    {
        $selection = (string) $this->option('library');
        $batch = filter_var($this->option('batch'), FILTER_VALIDATE_INT);

        if (! in_array($selection, ['all', 'site', 'user'], true)
            || ! is_int($batch) || $batch < 1 || $batch > 1000) {
            $this->error('Invalid library or batch size.');

            return self::INVALID;
        }

        $apply = (bool) $this->option('apply');

        if ($apply && (! $this->option('confirm-source-cleanup')
            || ! $this->option('backup-verified')
            || ! $this->option('maintenance-confirmed'))) {
            $this->error('Deletion requires --confirm-source-cleanup, --backup-verified, and --maintenance-confirmed.');

            return self::INVALID;
        }

        $totals = ['eligible' => 0, 'deleted' => 0, 'skipped' => 0, 'failed' => 0];

        foreach ($selection === 'all' ? ['site', 'user'] : [$selection] as $library) {
            $this->info(strtoupper($library).' source cleanup: '.($apply ? 'DELETE' : 'DRY RUN'));
            $result = $cleanup->cleanup($library, $apply, $batch);

            foreach (array_keys($totals) as $key) {
                $totals[$key] += $result[$key];
            }

            foreach ($result['errors'] as $error) {
                $this->error(sprintf('Audit #%d: %s', $error['audit_id'], $error['error']));
            }
        }

        $this->newLine();
        $this->table(['Result', 'Count'], [
            ['Eligible source objects', $totals['eligible']],
            ['Deleted source objects', $totals['deleted']],
            ['Skipped / already absent / still referenced', $totals['skipped']],
            ['Failed verification or deletion', $totals['failed']],
        ]);

        if (! $apply) {
            $this->warn('Dry run only. No source object was deleted.');
        }

        return $totals['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
