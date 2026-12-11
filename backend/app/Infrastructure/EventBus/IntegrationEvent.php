<?php

declare(strict_types=1);

namespace App\Infrastructure\EventBus;

use DateTimeImmutable;

interface IntegrationEvent
{
    public function eventType(): string;

    public function schemaVersion(): int;

    /** @return array<string, mixed> */
    public function payload(): array;

    public function occurredAt(): DateTimeImmutable;

    public function deduplicationKey(): ?string;

    public function correlationId(): ?string;

    public function causationId(): ?string;
}
