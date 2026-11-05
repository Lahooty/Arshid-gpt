<?php

declare(strict_types=1);

namespace App\Infrastructure\EventBus;

final class DatabaseEventBus implements EventBus
{
    public function __construct(
        private readonly OutboxMessageWriter $writer,
    ) {}

    public function publish(IntegrationEvent $event, string $tenantId): string
    {
        return $this->writer->record($event, $tenantId);
    }
}
