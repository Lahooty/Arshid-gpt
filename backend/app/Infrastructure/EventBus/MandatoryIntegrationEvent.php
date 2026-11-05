<?php

declare(strict_types=1);

namespace App\Infrastructure\EventBus;

/**
 * Marker for events that must bypass optional delivery suppression policies.
 */
interface MandatoryIntegrationEvent extends IntegrationEvent
{
}
