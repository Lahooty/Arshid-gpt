<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Queue;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Asset\Application\Media\GenerateMediaDerivatives;
use Modules\Asset\Domain\Media\LibraryType;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaAsset;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaAsset;
use Throwable;

final class ProcessMediaAssetJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public readonly int $assetId,
        public readonly string $tenantId,
        public readonly string $libraryType,
        public readonly ?int $ownerUserId,
    ) {}

    public function handle(GenerateMediaDerivatives $generator): void
    {
        $library = LibraryType::tryFrom($this->libraryType);
        if ($library === null) return;

        $asset = $library === LibraryType::SITE
            ? SiteMediaAsset::query()->forTenant($this->tenantId)->find($this->assetId)
            : UserMediaAsset::query()->forOwner($this->tenantId, (int) $this->ownerUserId)->find($this->assetId);
        if ($asset === null) return;

        try {
            $generator->execute($asset, $library, $this->tenantId, $this->ownerUserId);
        } catch (Throwable $exception) {
            $asset->forceFill(['processing_status' => 'failed'])->save();
            throw $exception;
        }
    }
}
