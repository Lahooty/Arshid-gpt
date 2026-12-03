<?php

declare(strict_types=1);

namespace Modules\Asset\Integration\Events;

use App\Infrastructure\EventBus\MandatoryIntegrationEvent;
use DateTimeImmutable;

final readonly class UserMediaBulkOperationCompleted implements MandatoryIntegrationEvent
{
    /**
     * @param array<string, int> $summary
     * @param array<int, array<string, mixed>> $results
     */
    public function __construct(
        private int $originalOwnerUserId,
        private int $operationActorUserId,
        private string $operation,
        private array $summary,
        private array $results,
        private ?string $requestId,
        private DateTimeImmutable $occurredAt,
    ) {}

    public function eventType(): string
    {
        return 'user_media.bulk_operation.completed';
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return [
            'original_owner_user_id' => $this->originalOwnerUserId,
            'operation_actor_user_id' => $this->operationActorUserId,
            'operation' => $this->operation,
            'summary' => $this->summary,
            'results' => $this->results,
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
        return null;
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
