<?php

declare(strict_types=1);

namespace App\Infrastructure\EventBus;

/** Installation-local outbox delivery; consumers must be idempotent (at-least-once). */
final readonly class IntegrationEventPublished
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public string $deliveryId,
        public string $messageId,
        public string $channel,
        public string $eventType,
        public int $schemaVersion,
        public array $payload,
        public ?string $correlationId = null,
        public ?string $causationId = null,
    ) {}
}
