<?php

declare(strict_types=1);

namespace Modules\Asset\Integration\Events;

use App\Infrastructure\EventBus\MandatoryIntegrationEvent;
use DateTimeImmutable;

final readonly class UserMediaAssetReturnedToOriginalOwner implements MandatoryIntegrationEvent
{
    public function __construct(
        private int $sourceAssetId,
        private int $destinationAssetId,
        private int $originalOwnerUserId,
        private int $operationActorUserId,
        private ?string $requestId,
        private DateTimeImmutable $occurredAt,
    ) {}

    public function eventType(): string
    {
        return 'user_media.asset.returned_to_original_owner';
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
            'operation' => 'move',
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
        return 'media-transfer:site-to-original-user:'.$this->sourceAssetId.':'.$this->destinationAssetId;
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
