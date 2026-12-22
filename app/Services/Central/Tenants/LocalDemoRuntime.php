<?php

namespace App\Services\Central\Tenants;

use Illuminate\Support\Facades\DB;

/** Strict local Docker identity; never confers grants based on APP_ENV alone. */
final class LocalDemoRuntime
{
    public static function verified(bool $provisioning = false): bool
    {
        $mode = config('tenancy.isolation_mode');
        if (! app()->environment('local') || ! in_array($mode, ['dev', 'stable'], true)
            || ($provisioning && ! app()->runningInConsole()) || tenancy()->initialized) {
            return false;
        }
        $base = $mode === 'dev' ? 'aydra-dev.localhost' : 'aydra.localhost';
        $url = parse_url((string) config('app.url'));
        if (! is_array($url) || ($url['scheme'] ?? null) !== 'http' || ($url['host'] ?? null) !== $base
            || isset($url['user']) || isset($url['pass']) || isset($url['path'])
            || isset($url['query']) || isset($url['fragment']) || config('tenancy.saas_base_domain') !== $base
            || ($mode === 'dev' && ($url['port'] ?? null) !== 8080)) {
            return false;
        }
        $central = DB::connection(config('tenancy.database.central_connection'));
        $accounts = $provisioning ? ["aydra_{$mode}_provisioning"] : ["aydra_{$mode}_app", "aydra_{$mode}_provisioning"];

        return $central->getDriverName() === 'mysql' && $central->getConfig('host') === 'mysql'
            && $central->getDatabaseName() === 'aydra' && in_array($central->getConfig('username'), $accounts, true);
    }
}
