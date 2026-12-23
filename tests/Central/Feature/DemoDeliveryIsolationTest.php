<?php

use App\Services\Central\Tenants\DemoDeliveryIsolation;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mime\Email;

test('demo delivery is blocked only inside its local dev scope', function (): void {
    $environment = app('env');
    $mode = config('tenancy.isolation_mode');
    $mailer = config('mail.default');
    $original = config()->all();
    app()->instance('env', 'local');
    config([
        'tenancy.isolation_mode' => 'dev',
        'mail.default' => 'smtp',
        'app.url' => 'http://aydra-dev.localhost:8080',
        'tenancy.saas_base_domain' => 'aydra-dev.localhost',
        'tenancy.database.central_connection' => 'demo_identity_probe',
        'database.connections.demo_identity_probe' => [
            'driver' => 'mysql', 'host' => 'mysql', 'database' => 'aydra',
            'username' => 'aydra_dev_provisioning', 'password' => '',
        ],
    ]);
    $event = new NotificationSending(new stdClass, new class extends Notification {}, 'mail');

    try {
        DemoDeliveryIsolation::run(function () use ($event): void {
            expect(config('mail.default'))->toBe('array')
                ->and(Event::until($event))->toBeFalse();
            expect(fn () => Queue::connection('sync')->push('UnexpectedDemoJob@handle'))
                ->toThrow(LogicException::class);
        });
        expect(config('mail.default'))->toBe('smtp')
            ->and(Event::until($event))->not->toBeFalse();
    } finally {
        app()->instance('env', $environment);
        DB::purge('demo_identity_probe');
        config([
            'tenancy.isolation_mode' => $mode, 'mail.default' => $mailer,
            'app.url' => $original['app']['url'],
            'tenancy.saas_base_domain' => $original['tenancy']['saas_base_domain'],
            'tenancy.database.central_connection' => $original['tenancy']['database']['central_connection'],
            'database.connections.demo_identity_probe' => null,
        ]);
    }
});

test('demo isolation refuses unverified stable contexts', function (): void {
    $mode = config('tenancy.isolation_mode');
    config(['tenancy.isolation_mode' => 'stable']);
    try {
        expect(fn () => DemoDeliveryIsolation::run(fn () => null))->toThrow(LogicException::class);
    } finally {
        config(['tenancy.isolation_mode' => $mode]);
    }
});

test('demo mail isolation restores the normal transport after a failure', function (): void {
    $environment = app('env');
    $mode = config('tenancy.isolation_mode');
    $mailer = config('mail.default');
    $original = config()->all();
    app()->instance('env', 'local');
    config([
        'tenancy.isolation_mode' => 'dev',
        'mail.default' => 'smtp',
        'app.url' => 'http://aydra-dev.localhost:8080',
        'tenancy.saas_base_domain' => 'aydra-dev.localhost',
        'tenancy.database.central_connection' => 'demo_identity_probe',
        'database.connections.demo_identity_probe' => [
            'driver' => 'mysql', 'host' => 'mysql', 'database' => 'aydra',
            'username' => 'aydra_dev_provisioning', 'password' => '',
        ],
    ]);
    $event = new MessageSending(new Email);

    try {
        expect(fn () => DemoDeliveryIsolation::run(function () use ($event): void {
            expect(Event::until($event))->toBeFalse();
            throw new RuntimeException('Interrupted demo');
        }))->toThrow(RuntimeException::class, 'Interrupted demo');
        expect(DemoDeliveryIsolation::active())->toBeFalse()
            ->and(config('mail.default'))->toBe('smtp')
            ->and(Event::until($event))->not->toBeFalse();
    } finally {
        app()->instance('env', $environment);
        DB::purge('demo_identity_probe');
        config([
            'tenancy.isolation_mode' => $mode, 'mail.default' => $mailer,
            'app.url' => $original['app']['url'],
            'tenancy.saas_base_domain' => $original['tenancy']['saas_base_domain'],
            'tenancy.database.central_connection' => $original['tenancy']['database']['central_connection'],
            'database.connections.demo_identity_probe' => null,
        ]);
    }
});
