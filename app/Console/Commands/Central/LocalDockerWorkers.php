<?php

namespace App\Console\Commands\Central;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

final class LocalDockerWorkers extends Command
{
    protected $signature = 'aydra:docker-workers {action=status : status ou check}';

    protected $description = 'Indiquer la configuration Docker locale actuelle.';

    public function handle(): int
    {
        if ($this->argument('action') === 'check') {
            return $this->checkConfiguration();
        }
        if ($this->argument('action') === 'status') {
            $this->line('Docker local : deployment/docker/compose.final.yml ; SMTP optionnel : deployment/docker/compose.smtp.yml.');

            return self::SUCCESS;
        }

        $this->error('Les anciennes actions Docker ne sont plus disponibles. Utilisez les fichiers Compose définitifs après vérification des files.');

        return self::FAILURE;
    }

    private function checkConfiguration(): int
    {
        if (! app()->environment('local') || tenancy()->initialized
            || config('database.connections.mysql.host') !== 'mysql'
            || config('queue.default') !== 'redis'
            || config('queue.connections.central-provisioning.driver') !== 'database'
            || ! is_writable(storage_path()) || ! is_writable((string) config('view.compiled'))) {
            $this->error('Configuration Docker locale ou stockage invalide.');

            return self::FAILURE;
        }

        try {
            $databases = [];
            foreach (config('aydra-workers.redis_connections') as $name) {
                $connection = config('database.redis.'.$name);
                if (($connection['host'] ?? null) !== 'redis' || ! empty($connection['url'])
                    || empty($connection['password']) || ! isset($connection['database'])) {
                    throw new \LogicException('Configuration Redis invalide.');
                }
                $databases[] = (int) $connection['database'];
                Redis::connection($name)->ping();
            }
            if (count(array_unique($databases)) !== count($databases)) {
                throw new \LogicException('Les connexions Redis doivent être séparées.');
            }
            $jobs = DB::table('jobs')->where('queue', 'tenant-provisioning');
            $available = (clone $jobs)->whereNull('reserved_at')->where('available_at', '<=', time())->count();
            $delayed = (clone $jobs)->whereNull('reserved_at')->where('available_at', '>', time())->count();
            $reserved = (clone $jobs)->whereNotNull('reserved_at')->count();
            $this->line("tenant-provisioning : disponibles $available, différés $delayed, réservés $reserved");
            foreach (['default', 'saas-documents'] as $queue) {
                $redis = Redis::connection('queues');
                $available = $redis->llen('queues:'.$queue);
                $delayed = $redis->zcard('queues:'.$queue.':delayed');
                $reserved = $redis->zcard('queues:'.$queue.':reserved');
                $this->line("$queue : disponibles $available, différés $delayed, réservés $reserved");
            }

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Contrôle impossible : vérifiez MySQL, Redis et les files.');

            return self::FAILURE;
        }
    }
}
