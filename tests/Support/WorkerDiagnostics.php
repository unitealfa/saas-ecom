<?php

namespace Tests\Support;

use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

final class WorkerDiagnostics
{
    private static ?\WeakMap $dispatchers = null;

    /** @param array<string, mixed> $options */
    public static function run(array $options, string $queue): string
    {
        self::$dispatchers ??= new \WeakMap;
        $dispatcher = Event::getFacadeRoot();
        if (! isset(self::$dispatchers[$dispatcher])) {
            $state = (object) ['stop' => null];
            $dispatcher->listen(WorkerStopping::class, static function (WorkerStopping $event) use ($state): void {
                $state->stop = $event;
            });
            self::$dispatchers[$dispatcher] = $state;
        }
        $state = self::$dispatchers[$dispatcher];
        $state->stop = null;

        try {
            $exit = Artisan::call('queue:work', $options);
            $stop = $state->stop;
        } finally {
            $state->stop = null;
        }
        $database = DB::connection(config('tenancy.database.central_connection'));
        $jobs = $database->table('jobs')->where('queue', $queue);
        $now = now()->getTimestamp();

        return json_encode([
            'exit' => $exit,
            'reason' => $stop?->reason?->value,
            'worker_memory_mb' => $stop?->memoryUsage,
            'memory_mb' => round(memory_get_usage(true) / 1048576, 2),
            'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
            'php_memory_limit' => ini_get('memory_limit'),
            'available' => (clone $jobs)->whereNull('reserved_at')->where('available_at', '<=', $now)->count(),
            'delayed' => (clone $jobs)->whereNull('reserved_at')->where('available_at', '>', $now)->count(),
            'reserved' => (clone $jobs)->whereNotNull('reserved_at')->count(),
            'failed' => $database->table('failed_jobs')->count(),
            'deployments' => $database->table('tenant_schema_deployments')->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all(),
        ], JSON_THROW_ON_ERROR);
    }
}
