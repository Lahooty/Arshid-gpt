<?php

declare(strict_types=1);

namespace App\Infrastructure\EventBus;

/**
 * An event tied to a versioned aggregate stream within this installation.
 */
interface AggregateIntegrationEvent extends IntegrationEvent
{
    public function aggregateType(): string;

    public function aggregateId(): string;
}
