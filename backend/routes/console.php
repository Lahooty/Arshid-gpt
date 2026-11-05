<?php

use App\Infrastructure\EventBus\OutboxRelay;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('event-bus:relay {--limit=100}', function (OutboxRelay $relay) {
    $published = $relay->relay((int) $this->option('limit'));

    $this->info("Published {$published} outbox deliveries.");
})->purpose('Publish due transactional outbox deliveries');
