<?php

use App\Models\Central\Users\User;
use App\Services\Central\Billing\SaasDocumentDeliveryService;
use App\Services\Central\Subscriptions\DefaultSubscription;
use App\Services\ReferenceCacheGeneration;
use App\Services\Tenant\Storefront\TemplateRegistry;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Validation\ValidationException;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\MasterSupervisor;

Schedule::useCache(config('cache.scheduler_store'));

Artisan::command('aydra:storefront-templates:validate', function (): int {
    try {
        $registry = app(TemplateRegistry::class);
        foreach (['header', 'footer', 'home', 'category'] as $family) {
            $registry->forFamily($family);
        }
    } catch (ValidationException $exception) {
        $this->error('Templates invalides : '.implode(' ', $exception->errors()['template'] ?? ['vérifier les schémas et les fichiers.']));

        return 1;
    } catch (Throwable) {
        $this->error('Impossible de vérifier les templates storefront.');

        return 1;
    }
    $this->info('Templates storefront valides.');

    return 0;
})->purpose('Valider les templates storefront et leurs schémas');

Artisan::command('aydra:horizon-health', function (): int {
    $basename = MasterSupervisor::basename();

    $masters = collect(
        app(MasterSupervisorRepository::class)->all()
    )->filter(fn ($item): bool => str_starts_with($item->name, $basename.'-')
        && $item->status === 'running'
        && $item->environment === app()->environment()
    );

    if ($masters->count() !== 1) {
        $this->error('Expected exactly one running local Horizon master.');

        return 1;
    }

    $master = $masters->first();

    $pid = (int) ($master->pid ?? 0);

    if ($pid <= 1 || ! function_exists('posix_kill') || ! posix_kill($pid, 0)) {
        $this->error('Horizon master process is not available.');

        return 1;
    }

    $supervisors = app(
        SupervisorRepository::class
    )->all();

    foreach (config('horizon.defaults') as $name => $expected) {
        $match = collect($supervisors)->first(
            fn ($item): bool => $item->master === $master->name
                && $item->name === $master->name.':'.$name
        );

        if ($match === null || $match->status !== 'running') {
            $this->error("Supervisor {$name} is not running.");

            return 1;
        }

        $queue = implode(',', $expected['queue']);

        if (
            ($match->options['connection'] ?? null) !== $expected['connection']
            || (string) ($match->options['timeout'] ?? '') !== (string) $expected['timeout']
            || (string) ($match->options['maxTries'] ?? '') !== (string) $expected['tries']
            || ($match->options['queue'] ?? null) !== $queue
            || (int) ($match->processes[$expected['connection'].':'.$queue] ?? 0) < 1
        ) {
            $this->error("Invalid configuration or missing worker: {$name}.");

            return 1;
        }
    }

    $this->info('Horizon master and all expected supervisors are healthy.');

    return 0;
});

if (config('queue.default') === 'redis') {
    Schedule::command('horizon:snapshot')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
}

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('aydra:reconcile-saas-deliveries', function () {
    $count = app(
        SaasDocumentDeliveryService::class
    )->reconcileStale();

    $this->info($count.' envoi(s) à vérifier ou relancer.');
})->purpose('Réconcilier les envois SaaS bloqués.');

Artisan::command('aydra:resolve-subscriptions', function () {
    User::whereHas('subscriptions', fn ($query) => $query->dueForResolution())
        ->orderBy('id')->chunkById(100, function ($owners): void {
            foreach ($owners as $owner) {
                app(DefaultSubscription::class)->ensure($owner);
            }
        });
})->purpose('Actualiser les abonnements arrivés à échéance.');

Schedule::command('aydra:retry-tenant-provisioning --scheduled')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('aydra:schedule-tenant-migrations')->everyMinute()->withoutOverlapping()->onOneServer();

Schedule::command('aydra:reconcile-saas-deliveries')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('aydra:resolve-subscriptions')->everyFiveMinutes()->withoutOverlapping()->onOneServer();

Artisan::command('aydra:prune-reference-cache {--dry-run}', function (): void {
    if (! ReferenceCacheGeneration::enabled() || ReferenceCacheGeneration::directReads()) {
        $this->info('Reference cache is disabled.');

        return;
    }

    $count = ReferenceCacheGeneration::shared()->prune((bool) $this->option('dry-run'));
    $this->info($count.' reference cache entries.');
})->purpose('Remove expired, superseded or abandoned reference cache files.');

Artisan::command('aydra:recover-reference-cache {identity} {--offline}', function (): int {
    if (! $this->option('offline') || ! ReferenceCacheGeneration::configured()
        || ReferenceCacheGeneration::enabled() || ! ReferenceCacheGeneration::directReads()) {
        $this->error('Stop every process using the namespace and confirm with --offline. Disable validation and enable direct reads.');

        return 1;
    }

    $identity = $this->argument('identity');
    if (! is_string($identity)) {
        $this->error('Invalid cache identity.');

        return 1;
    }

    if (! ReferenceCacheGeneration::shared()->recoverOffline($identity)) {
        $this->error('Recovery failed. Keep the namespace offline.');

        return 1;
    }

    $this->info('Fresh generation published.');

    return 0;
})->purpose('Recover one reference cache scope during an offline maintenance window.');

Schedule::command('aydra:prune-reference-cache')->daily()->withoutOverlapping()->onOneServer();
