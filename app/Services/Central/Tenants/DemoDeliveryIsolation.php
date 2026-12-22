<?php

namespace App\Services\Central\Tenants;

use App\Jobs\Central\ProvisionTenantDatabase;
use Closure;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\Event;
use LogicException;
use Stancl\Tenancy\Jobs\CreateDatabase;

final class DemoDeliveryIsolation
{
    private static bool $queueGuardRegistered = false;

    private static ?object $dispatcher = null;

    private static int $depth = 0;

    public static function active(): bool
    {
        return self::$depth > 0;
    }

    public static function run(Closure $callback): mixed
    {
        if (! LocalDemoRuntime::verified(provisioning: true)) {
            throw new LogicException('Demo delivery isolation is restricted to verified local DEV/STABLE provisioning.');
        }
        $dispatcher = Event::getFacadeRoot();
        if (self::$dispatcher !== $dispatcher) {
            Event::listen(MessageSending::class, fn () => self::active() ? false : null);
            Event::listen(NotificationSending::class, fn () => self::active() ? false : null);
            self::$dispatcher = $dispatcher;
        }
        if (! self::$queueGuardRegistered) {
            Queue::createPayloadUsing(function (?string $connection, ?string $queue, array $payload): array {
                if (self::active() && ! in_array($payload['displayName'] ?? null,
                    [ProvisionTenantDatabase::class, CreateDatabase::class], true)) {
                    throw new LogicException('Unexpected queued job during demo initialization.');
                }

                return [];
            });
            self::$queueGuardRegistered = true;
        }
        $previousMailer = config('mail.default');
        config(['mail.default' => 'array']);
        self::$depth++;
        try {
            return $callback();
        } finally {
            self::$depth--;
            config(['mail.default' => $previousMailer]);
        }
    }
}
