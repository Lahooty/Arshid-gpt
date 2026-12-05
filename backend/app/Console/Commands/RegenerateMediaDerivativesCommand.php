<?php

declare(strict_types=1);

namespace App\\Console\\Commands;

use Illuminate\\Console\\Command;
use Illuminate\\Support\\Facades\\DB;
use Modules\\Asset\\Application\\Services\\RegenerateMediaDerivatives;
use Throwable;

final class RegenerateMediaDerivativesCommand extends Command
{
    protected $signature = 'media:derivatives-regenerate
        {--library=all : site, user, or all}
        {--batch=100 : Number of image assets per database batch}
        {--after-id=0 : Resume after this asset ID}
        {--apply : Rebuild outdated derivatives; otherwise perform a dry run}';

    protected $description = 'Regenerate outdated image derivatives from verified canonical originals.';

    public function handle(RegenerateMediaDerivatives $regenerator): int
    {
        $selection = (string) $this->option('library');
        $batch = filter_var($this->option('batch'), FILTER_VALIDATE_INT);
        $afterId = filter_var($this->option('after-id'), FILTER_VALIDATE_INT);

        if (! in_array($selection, ['all', 'site', 'user'], true)
            || ! is_int($batch) || $batch < 1 || $batch > 1000
            || ! is_int($afterId) || $afterId < 0) {
            $this->error('Invalid options. Check library, batch, and after-id.');

            return self::INVALID;
        }

        $apply = (bool) $this->option('apply');
        $totals = ['scanned' => 0, 'current' => 0, 'needs_regeneration' => 0, 'regenerated' => 0, 'skipped' => 0, 'failed' => 0];
        $checkpoints = [];

        foreach ($selection === 'all' ? ['site', 'user'] : [$selection] as $library) {
            $table = $library === 'site' ? 'site_media_assets' : 'user_media_assets';
            $this->info(strtoupper($library).' image derivatives: '.($apply ? 'APPLY' : 'DRY RUN'));
            $lastId = $afterId;

            DB::table($table)
                ->where('id', '>', $afterId)
                ->whereNull('deleted_at')
                ->where('processing_status', 'ready')
                ->where('mime_type', 'like', 'image/%')
                ->orderBy('id')
                ->chunkById($batch, function ($assets) use ($regenerator, $library, $apply, &$totals, &$lastId): void {
                    foreach ($assets as $asset) {
                        $lastId = (int) $asset->id;
                        $totals['scanned']++;

                        try {
                            $assessment = $regenerator->assess($library, $asset);
                            if ($assessment['status'] === 'current') {
                                $totals['current']++;
                                continue;
                            }

                            if ($assessment['status'] === 'skipped') {
                                $totals['skipped']++;
                                continue;
                            }

                            if ($assessment['status'] === 'failed') {
                                $totals['failed']++;
                                $this->warn(sprintf('%s asset #%d: %s', $library, $asset->id, $assessment['reason']));
                                continue;
                            }

                            $totals['needs_regeneration']++;
                            if ($apply) {
                                $result = $regenerator->regenerate($library, $asset);
                                if ($result['status'] === 'regenerated') {
                                    $totals['regenerated']++;
                                } elseif ($result['status'] === 'skipped') {
                                    $totals['skipped']++;
                                } else {
                                    $totals['current']++;
                                }
                            }
                        } catch (Throwable $exception) {
                            $totals['failed']++;
                            $this->error(sprintf('%s asset #%d failed: %s', $library, $asset->id, $exception->getMessage()));
                        }
                    }
                }, 'id');

            $checkpoints[$library] = $lastId;
            $this->line(sprintf('Resume checkpoint (%s): --after-id=%d', $library, $lastId));
        }

        $this->newLine();
        $this->table(['Result', 'Count'], [
            ['Scanned image assets', $totals['scanned']],
            ['Already current', $totals['current']],
            ['Need regeneration', $totals['needs_regeneration']],
            ['Successfully regenerated', $totals['regenerated']],
            ['Skipped by policy or format', $totals['skipped']],
            ['Failed', $totals['failed']],
        ]);

        if (! $apply) {
            $this->warn('Dry run only. No derivative records or files were changed.');
        } else {
            $this->warn('Canonical originals were not modified. Review failures and rerun from the reported checkpoint if needed.');
        }

        return $totals['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
