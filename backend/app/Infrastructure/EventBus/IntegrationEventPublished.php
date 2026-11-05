<?php

declare(strict_types=1);

namespace App\Infrastructure\EventBus;

/**
 * Dispatched after an outbox delivery has been claimed by the relay.
 *
 * Consumers must be idempotent because delivery is at-least-once.
 */
final readonly class IntegrationEventPublished
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public string $deliveryId,
        public string $messageId,
        public string $tenantId,
        public string $channel,
        public string $eventType,
        public int $schemaVersion,
        public array $payload,
    ) {}
}
