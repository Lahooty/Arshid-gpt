<?php

declare(strict_types=1);

namespace App\Infrastructure\EventBus;

/** A mandatory internal replication event associated with an ordered aggregate. */
interface MandatoryAggregateIntegrationEvent extends AggregateIntegrationEvent, MandatoryReplicationIntegrationEvent {}
