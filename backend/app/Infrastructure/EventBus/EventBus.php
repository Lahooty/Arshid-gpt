<?php

declare(strict_types=1);

namespace App\Infrastructure\EventBus;

interface EventBus
{
    /**
     * Persist the event in the transactional outbox.
     * The caller supplies tenant identity from trusted server-side account context.
     */
    public function publish(IntegrationEvent $event, string $tenantId): string;
}
