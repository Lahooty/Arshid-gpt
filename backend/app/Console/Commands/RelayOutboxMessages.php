<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Infrastructure\EventBus\OutboxRelay;
use Illuminate\Console\Command;

final class RelayOutboxMessages extends Command
{
    protected $signature = 'event-bus:relay {--limit=100 : Maximum deliveries to process}';

    protected $description = 'Publish due transactional outbox deliveries';

    public function handle(OutboxRelay $relay): int
    {
        $published = $relay->relay((int) $this->option('limit'));

        $this->info("Published {$published} outbox deliveries.");

        return self::SUCCESS;
    }
}
