<?php

declare(strict_types=1);

namespace App\Infrastructure\EventBus;

interface EventBus
{
    /**
     * Persist the event in the installation-local transactional outbox.
     */
    public function publish(IntegrationEvent $event): string;
}
