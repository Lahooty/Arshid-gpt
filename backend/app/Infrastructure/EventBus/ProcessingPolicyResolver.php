<?php

declare(strict_types=1);

namespace App\Infrastructure\EventBus;

use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

final class ProcessingPolicyResolver
{
    public function replicationMode(string $eventType): ProcessingMode
    {
        return $this->resolve('replication_policies', $eventType);
    }

    public function notificationMode(string $eventType): ProcessingMode
    {
        return $this->resolve('notification_delivery_policies', $eventType);
    }

    private function resolve(string $table, string $eventType): ProcessingMode
    {
        $mode = DB::table($table)
            ->where('event_type', $eventType)
            ->value('mode');

        if ($mode === null) {
            $mode = DB::table($table)
                ->where('event_type', '*')
                ->value('mode');
        }

        if ($mode === null) {
            return ProcessingMode::REALTIME;
        }

        return ProcessingMode::tryFrom($mode)
            ?? throw new UnexpectedValueException('Unsupported processing mode stored in policy.');
    }
}
