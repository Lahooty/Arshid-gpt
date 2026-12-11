<?php

declare(strict_types=1);

namespace App\Infrastructure\EventBus;

interface EventBus
{
    /** Persist an installation-local event in the transactional outbox. */
    public function publish(IntegrationEvent $event): string;
}
