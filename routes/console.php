<?php

use App\Models\Central\Users\User;
use App\Services\Central\Billing\SaasDocumentDeliveryService;
use App\Services\Central\Subscriptions\DefaultSubscription;
use App\Services\ReferenceCacheGeneration;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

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

    if (! ReferenceCacheGeneration::shared()->recoverOffline((string) $this->argument('identity'))) {
        $this->error('Recovery failed. Keep the namespace offline.');

        return 1;
    }

    $this->info('Fresh generation published.');

    return 0;
})->purpose('Recover one reference cache scope during an offline maintenance window.');

Schedule::command('aydra:prune-reference-cache')->daily()->withoutOverlapping()->onOneServer();
