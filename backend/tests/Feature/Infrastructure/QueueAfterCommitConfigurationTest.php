<?php

declare(strict_types=1);

namespace Tests\Feature\Infrastructure;

use Tests\TestCase;

final class QueueAfterCommitConfigurationTest extends TestCase
{
    public function test_all_async_queue_connections_wait_for_database_commit(): void
    {
        foreach (['database', 'beanstalkd', 'sqs', 'redis'] as $connection) {
            self::assertTrue(
                config("queue.connections.{$connection}.after_commit"),
                "{$connection} jobs must not run before their database transaction commits.",
            );
        }
    }
}
