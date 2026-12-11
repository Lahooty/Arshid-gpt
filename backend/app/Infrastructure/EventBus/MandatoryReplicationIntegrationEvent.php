<?php

declare(strict_types=1);

namespace App\Infrastructure\EventBus;

/**
 * Marks events whose replication delivery is required for internal consistency.
 * Notification delivery remains governed by its independent policy.
 */
interface MandatoryReplicationIntegrationEvent extends IntegrationEvent {}
