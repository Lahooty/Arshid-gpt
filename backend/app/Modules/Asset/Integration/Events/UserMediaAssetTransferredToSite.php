<?php

declare(strict_types=1);

namespace Modules\Asset\Integration\Events;

use App\Infrastructure\EventBus\MandatoryIntegrationEvent;
use DateTimeImmutable;

final readonly class UserMediaAssetTransferredToSite implements MandatoryIntegrationEvent
{
    public function __construct(
        private int $sourceAssetId,
        private int $destinationAssetId,
        private int $originalOwnerUserId,
        private int $operationActorUserId,
        private string $operation,
        private ?string $requestId,
        private DateTimeImmutable $occurredAt,
    ) {}

    public function eventType(): string
    {
        return 'user_media.asset.transferred_to_site';
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return [
            'source_asset_id' => $this->sourceAssetId,
            'destination_asset_id' => $this->destinationAssetId,
            'original_owner_user_id' => $this->originalOwnerUserId,
            'operation_actor_user_id' => $this->operationActorUserId,
            'operation' => $this->operation,
            'request_id' => $this->requestId,
            'occurred_at' => $this->occurredAt->format(DATE_ATOM),
        ];
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function deduplicationKey(): ?string
    {
        return 'media-transfer:user-to-site:'.$this->sourceAssetId.':'.$this->destinationAssetId;
    }

    public function correlationId(): ?string
    {
        return $this->requestId;
    }

    public function causationId(): ?string
    {
        return null;
    }
}
