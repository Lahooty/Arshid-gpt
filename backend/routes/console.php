<?php

use App\Console\Commands\DispatchDueAutomationCampaignRuns;
use App\Infrastructure\EventBus\OutboxRelay;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('event-bus:relay {--limit=100}', function (OutboxRelay $relay) {
    $published = $relay->relay((int) $this->option('limit'));

    $this->info("Published {$published} outbox deliveries.");
})->purpose('Publish due transactional outbox deliveries');

Artisan::resolveCommands([DispatchDueAutomationCampaignRuns::class]);

Schedule::command('event-bus:relay --limit=100')
    ->everyTenSeconds()
    ->withoutOverlapping();

Schedule::command('automation:dispatch-due-runs --limit=100')
    ->everyMinute()
    ->withoutOverlapping();
