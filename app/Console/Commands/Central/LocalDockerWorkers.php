<?php

namespace App\Console\Commands\Central;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final class LocalDockerWorkers extends Command
{
    protected $signature = 'aydra:docker-workers {action=status : auto-start, dev-start, start, check, status, stop, restart, refresh, logs or probe}';

    protected $description = 'Superviser les workers Docker locaux Aydra, sans agir sur la production.';

    private const array MYSQL_WORKERS = ['documents', 'account-mail'];

    private const array SERVICES = ['provisioning', ...self::MYSQL_WORKERS, 'horizon', 'scheduler'];

    public function handle(): int
    {
        $action = $this->argument('action');
        if ($action === 'refresh') {
            if (getenv('AYDRA_DOCKER_SOURCE') !== 'image') {
                $this->error('Sélectionnez AYDRA_DOCKER_SOURCE=image pour actualiser les images.');

                return self::FAILURE;
            }
            $action = 'restart';
        }
        if ($action === 'probe') {
            return $this->probe();
        }
        if ($action === 'probe-drained') {
            if (PHP_OS_FAMILY !== 'Linux' || getenv('AYDRA_DOCKER_WORKER') !== '1' || ! app()->environment('local') || tenancy()->initialized) {
                return self::FAILURE;
            }
            try {
                $this->assertLocalConfig(true);
                $this->assertRedisQueuesDrained();

                return self::SUCCESS;
            } catch (Throwable) {
                $this->error('Vérifiez les files Redis avant de reprendre les workers MySQL.');

                return self::FAILURE;
            }
        }
        if (! app()->environment('local') || tenancy()->initialized || PHP_OS_FAMILY !== 'Windows') {
            if (in_array($action, ['auto-start', 'dev-start'], true)) {
                return self::SUCCESS;
            }
            $this->error('Commande réservée à Windows et APP_ENV=local.');

            return self::FAILURE;
        }
        $driver = config('aydra-workers.driver');
        if ($driver !== 'docker') {
            if ($action === 'auto-start' || ($action === 'dev-start' && $driver === 'off')) {
                return self::SUCCESS;
            }
            if ($action === 'dev-start' && $driver === 'windows') {
                return $this->call('aydra:local-queue', ['action' => 'start']);
            }
            if (! in_array($action, ['status', 'stop', 'logs'], true)) {
                $this->error('Activez AYDRA_LOCAL_WORKERS=docker dans le .env local.');

                return self::FAILURE;
            }
        }
        if (! in_array($action, ['auto-start', 'dev-start', 'start', 'check', 'status', 'stop', 'restart', 'logs'], true)) {
            $this->error('Action inconnue.');

            return self::FAILURE;
        }
        $lock = fopen(storage_path('framework/aydra-docker.lock'), 'c');
        if ($lock === false) {
            $this->error('Impossible de créer le verrou de supervision local.');

            return self::FAILURE;
        }
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Une autre commande Docker Aydra est déjà en cours.');
            }
            // Only the local Docker Desktop engine, never a remote Docker context.
            $context = new Process(['docker', 'context', 'inspect', '--format', '{{.Endpoints.docker.Host}}'], base_path());
            $context->setTimeout(15);
            $context->mustRun();
            if (! in_array(trim($context->getOutput()), ['npipe:////./pipe/docker_engine', 'npipe:////./pipe/dockerDesktopLinuxEngine'], true)
                || getenv('DOCKER_HOST') || getenv('DOCKER_CONTEXT')) {
                throw new RuntimeException('Utilisez le contexte Docker Desktop local sans DOCKER_HOST ni DOCKER_CONTEXT forcé.');
            }
            $this->runProcess(['docker', 'info', '--format', '{{.OSType}}'], [], false, 30, 'linux');
            $this->runProcess(['docker', 'compose', 'version'], [], false, 30);
            $dockerfile = base_path('deployment/docker/Dockerfile');
            $image = 'aydra-workers-local:'.substr(hash_file('sha256', $dockerfile), 0, 16);
            $webDockerfile = base_path('deployment/docker/Dockerfile.web');
            $webImage = 'aydra-web-local:'.substr(hash_file('sha256', $webDockerfile), 0, 16);
            $project = 'aydra-'.substr(hash('sha256', strtolower(str_replace('\\', '/', base_path()))), 0, 12);
            $lockHash = hash('sha256', hash_file('sha256', base_path('composer.json')).hash_file('sha256', base_path('composer.lock')).$image.hash_file('sha256', base_path('deployment/docker/install-dependencies.sh')));
            $alpine = getenv('AYDRA_DOCKER_RUNTIME') === 'alpine';
            if ($alpine) {
                $lockHash = hash('sha256', $lockHash.hash_file('sha256', base_path('package.json')).hash_file('sha256', base_path('package-lock.json')).hash_file('sha256', base_path('vite.config.js')));
            }
            $mailHost = (string) config('mail.mailers.smtp.host');
            if (in_array($mailHost, ['localhost', '127.0.0.1', '::1'], true)) {
                $mailHost = 'host.docker.internal';
            }
            $revision = $this->revision($lockHash);
            $sourceMode = getenv('AYDRA_DOCKER_SOURCE') === 'image';
            if ($alpine && ! $sourceMode) {
                throw new RuntimeException('Le runtime Alpine exige AYDRA_DOCKER_SOURCE=image.');
            }
            $sourceImage = 'aydra-source-local:'.substr($revision, 0, 24);
            $env = [
                'AYDRA_WORKER_IMAGE' => $image,
                'AYDRA_WEB_IMAGE' => $webImage,
                'AYDRA_VENDOR_VOLUME' => $project.'-vendor-'.substr($lockHash, 0, 16),
                'AYDRA_CONTAINER_MAIL_HOST' => $mailHost,
                'AYDRA_CONFIG_SIGNATURE' => $this->signatureForConfig(),
                'AYDRA_WORKER_REVISION' => $revision,
                'AYDRA_SOURCE_WORKER_IMAGE' => 'aydra-source-worker:'.substr($revision, 0, 24),
                'AYDRA_SOURCE_WEB_IMAGE' => 'aydra-source-web:'.substr($revision, 0, 24),
                'AYDRA_SOURCE_NGINX_IMAGE' => 'aydra-source-nginx:'.substr($revision, 0, 24),
            ];
            $socket = getenv('AYDRA_DOCKER_REDIS_TRANSPORT') === 'socket';
            if ($alpine && $socket) {
                throw new RuntimeException('Le runtime Alpine expérimental exige Redis TCP.');
            }
            if ($alpine) {
                foreach (['WORKER', 'WEB', 'NGINX'] as $kind) {
                    $env['AYDRA_SOURCE_'.$kind.'_IMAGE'] = 'aydra-alpine-'.strtolower($kind).':'.substr($revision, 0, 24);
                }
            }
            $web = $socket || getenv('AYDRA_DOCKER_WEB') === '1';
            if ($sourceMode && ! $web) {
                throw new RuntimeException('Le mode image exige AYDRA_DOCKER_WEB=1.');
            }
            $services = [...self::SERVICES, ...($web ? ['nginx', 'php-fpm'] : [])];
            $compose = ['docker', 'compose', '--profile', '*', '--project-name', $project, '--env-file', base_path('deployment/docker/compose.env'), '-f', base_path('deployment/docker/compose.yml')];
            if ($web) {
                array_push($compose, '-f', base_path('deployment/docker/compose.web.yml'));
            }
            if ($sourceMode) {
                array_push($compose, '-f', base_path('deployment/docker/compose.image.yml'));
            }
            if ($alpine) {
                array_push($compose, '-f', base_path('deployment/docker/compose.alpine.yml'));
            }
            if ($socket) {
                array_push($compose, '-f', base_path('deployment/docker/compose.socket.yml'));
            }
            $this->assertTransportCompatible($project, $socket, $web);
            if (in_array($action, ['status', 'stop', 'logs'], true)) {
                $args = match ($action) {
                    'status' => ['ps', '-a'],
                    'stop' => ['stop', ...$services],
                    'logs' => ['logs', '--tail=100', ...$services, 'redis'],
                };
                $this->runProcess([...$compose, ...$args], $env);
                if ($action === 'stop') {
                    $this->runProcess([...$compose, 'stop', 'redis'], $env);
                }

                return self::SUCCESS;
            }
            $this->assertLocalConfig(false);
            $this->assertWindowsWorkersStopped();
            $inspect = new Process(['docker', 'image', 'inspect', $image], base_path());
            $inspect->setTimeout(30);
            $inspect->run();
            if (! $alpine && ! $inspect->isSuccessful()) {
                $this->info('Construction locale du runtime PHP Aydra.');
                $this->runProcess(['docker', 'build', '--tag', $image, '--file', $dockerfile, base_path('deployment/docker')], [], true, 1800);
            }
            if ($web && ! $alpine) {
                $inspectWeb = new Process(['docker', 'image', 'inspect', $webImage], base_path());
                $inspectWeb->setTimeout(30);
                $inspectWeb->run();
                if (! $inspectWeb->isSuccessful()) {
                    $this->runProcess(['docker', 'build', '--tag', $webImage, '--file', $webDockerfile, base_path('deployment/docker')], [], true, 1800);
                }
            }
            if ($sourceMode && ! $alpine) {
                $this->runProcess(['docker', 'build', '--tag', $sourceImage, '--file', base_path('deployment/docker/Dockerfile.snapshot'), base_path()], [], true, 1800);
                if ($this->revision($lockHash) !== $revision) {
                    throw new RuntimeException('Le code a changé pendant la construction. Relancez la commande.');
                }
                foreach (['worker' => 'AYDRA_SOURCE_WORKER_IMAGE', 'web' => 'AYDRA_SOURCE_WEB_IMAGE', 'nginx' => 'AYDRA_SOURCE_NGINX_IMAGE'] as $target => $key) {
                    $this->runProcess(['docker', 'build', '--target', $target, '--tag', $env[$key],
                        '--build-arg', 'AYDRA_SOURCE_IMAGE='.$sourceImage, '--build-arg', 'AYDRA_WORKER_BASE='.$image,
                        '--build-arg', 'AYDRA_WEB_BASE='.$webImage, '--file', base_path('deployment/docker/Dockerfile.image'), base_path()], [], true, 1800);
                }
            }
            if ($alpine) {
                foreach (['worker' => 'AYDRA_SOURCE_WORKER_IMAGE', 'web' => 'AYDRA_SOURCE_WEB_IMAGE', 'nginx' => 'AYDRA_SOURCE_NGINX_IMAGE'] as $target => $key) {
                    $this->runProcess(['docker', 'build', '--target', $target, '--tag', $env[$key],
                        '--file', base_path('deployment/docker/Dockerfile.alpine'), base_path()], [], true, 1800);
                }
                if ($this->revision($lockHash) !== $revision) {
                    throw new RuntimeException('Le code a changé pendant la construction. Relancez la commande.');
                }
            }
            $this->runProcess([...$compose, 'config', '--quiet'], $env, false, 30);
            // Do not replace dependencies used by a running worker: volume is keyed by lock/image.
            if (! $alpine) {
                $this->runProcess([...$compose, 'run', '--rm', '--no-deps', 'dependencies'], $env, true, 900);
            }
            if ($action === 'restart' || ($sourceMode && $action !== 'check')) {
                $this->runProcess([...$compose, 'stop', ...$services], $env, true, 420);
            }
            $redisOptions = $action === 'restart' ? ['--force-recreate'] : [];
            $this->runProcess([...$compose, 'up', '-d', '--no-deps', '--wait', '--wait-timeout', '60', ...$redisOptions, 'redis'], $env, true, 120);
            $runId = $socket ? $this->socketRedisRunId($compose, $env) : $this->redisRunId();
            $this->runProcess([...$compose, 'run', '--rm', '--no-deps', '-e', 'AYDRA_REDIS_RUN_ID='.$runId, '--entrypoint', 'php',
                'provisioning', 'artisan', 'aydra:docker-workers', 'probe', '--no-interaction'], $env, true, 120);
            if ($action === 'check') {
                $this->info('Précontrôles réussis. Redis reste actif. Aucun worker permanent démarré par cette commande.');

                return self::SUCCESS;
            }
            $redisQueues = config('queue.default') === 'redis';
            $this->runProcess([...$compose, 'stop', ...($redisQueues ? self::MYSQL_WORKERS : ['horizon'])], $env);
            if (! $redisQueues) {
                if ($socket) {
                    $this->runProcess([...$compose, 'run', '--rm', '--no-deps', '--entrypoint', 'php', 'provisioning',
                        'artisan', 'aydra:docker-workers', 'probe-drained', '--no-interaction'], $env, true, 120);
                } else {
                    $this->assertRedisQueuesDrained();
                }
            }
            $workers = $redisQueues ? ['provisioning', 'horizon', 'scheduler'] : ['provisioning', ...self::MYSQL_WORKERS, 'scheduler'];
            $this->runProcess([...$compose, 'up', '-d', '--no-deps', '--wait', '--wait-timeout', '60', ...$workers], $env, true, 600);
            if ($web) {
                $this->runProcess([...$compose, 'up', '-d', '--wait', '--wait-timeout', '60', 'php-fpm', 'nginx'], $env, true, 180);
            }
            $this->runProcess([...$compose, 'ps'], $env);
            $this->info('Conteneurs démarrés. Leur état ne prouve pas la réussite des jobs.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            // Never dump Process exceptions, environment, credentials or configuration.
            $this->error($exception instanceof RuntimeException && ! $exception instanceof \Symfony\Component\Process\Exception\ExceptionInterface
                ? $exception->getMessage() : 'Démarrage Docker impossible. Vérifiez Docker Desktop, la configuration locale et les journaux.');

            return self::FAILURE;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function assertLocalConfig(bool $container): void
    {
        $host = config('database.connections.mysql.host');
        $redisQueues = config('queue.default') === 'redis';
        if (! in_array($host, $container ? ['host.docker.internal'] : ['127.0.0.1', 'localhost'], true)
            || config('database.default') !== 'mysql'
            || config('tenancy.database.central_connection') !== 'mysql'
            || config('database.connections.mysql.url') || config('database.connections.mysql.unix_socket')
            || config('database.connections.mysql.options')
            || ! in_array(config('queue.default'), ['database', 'redis'], true)
            || config('queue.connections.database.connection') !== 'mysql'
            || config('queue.connections.database.queue') !== 'default'
            || config('queue.connections.central-provisioning.driver') !== 'database'
            || config('queue.connections.central-provisioning.connection') !== 'mysql'
            || config('queue.account_mail_connection') !== config('queue.default')
            || (int) config('queue.connections.database.retry_after') <= 60
            || (int) config('queue.connections.central-provisioning.retry_after') <= 300
            || ! in_array(config('cache.default'), ['database', 'redis'], true)
            || config('session.driver') !== 'database'
            || ($redisQueues && (int) config('queue.connections.redis.retry_after') <= 60)
            || config('filesystems.default') !== 'local'
            || config('mail.mailers.smtp.url')
            || ! config('app.key') || app()->configurationIsCached()) {
            throw new RuntimeException('Configuration locale incompatible : vérifier .env, MySQL local, queues, cache database, stockage local, APP_KEY et config:clear. Aucun accès distant autorisé.');
        }

        if (! extension_loaded('redis') || config('database.redis.client') !== 'phpredis') {
            throw new RuntimeException('Activez PhpRedis sur le PHP local et conservez REDIS_CLIENT=phpredis.');
        }

        $databases = [];
        foreach (config('aydra-workers.redis_connections') as $name) {
            $connection = config('database.redis.'.$name);
            $database = filter_var($connection['database'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 15]]);
            $socket = $container && getenv('AYDRA_DOCKER_REDIS_TRANSPORT') === 'socket';
            if ($connection['host'] !== ($socket ? '/run/redis/redis.sock' : ($container ? 'redis' : '127.0.0.1')) || (string) $connection['port'] !== ($socket ? '0' : '6379')
                || $connection['url'] || ! in_array($connection['username'], [null, '', 'default'], true)
                || ! preg_match('/\A[0-9a-f]{64}\z/', (string) $connection['password'])
                || $database === false || in_array($database, $databases, true)) {
                throw new RuntimeException('Configuration Redis locale invalide. Vérifiez le fichier de mot de passe, le port 6379 et les bases distinctes.');
            }
            $databases[] = $database;
        }
    }

    private function signatureForConfig(): string
    {
        // Host aliases differ intentionally. Compare effective credentials and other settings without printing them.
        $keys = ['app.env', 'app.url', 'database.default', 'database.connections.mysql.database', 'database.connections.mysql.port',
            'database.connections.mysql.username', 'database.connections.mysql.password', 'database.connections.mysql.charset',
            'database.connections.mysql.collation', 'tenancy.database.central_connection', 'queue.default', 'queue.account_mail_connection',
            'queue.connections.database.connection', 'queue.connections.database.queue', 'queue.connections.database.retry_after',
            'queue.connections.central-provisioning.connection', 'queue.connections.central-provisioning.retry_after', 'cache.default',
            'cache.prefix', 'cache.limiter', 'cache.scheduler_store', 'permission.cache.store',
            'session.driver', 'session.store', 'session.connection', 'horizon.prefix', 'central.reference_cache',
            'queue.connections.redis', 'queue.documents_connection', 'filesystems.default', 'mail.default', 'mail.mailers.smtp.port', 'mail.mailers.smtp.username',
            'database.redis.client', 'database.redis.options',
            'mail.mailers.smtp.password', 'mail.mailers.smtp.scheme', 'mail.mailers.smtp.timeout', 'mail.from.address', 'mail.from.name'];
        $values = array_map(fn (string $key): mixed => config($key), $keys);
        $mailHost = (string) config('mail.mailers.smtp.host');
        $values[] = in_array($mailHost, ['localhost', '127.0.0.1', '::1'], true) ? 'host.docker.internal' : $mailHost;
        foreach (config('aydra-workers.redis_connections') as $name) {
            $ignored = getenv('AYDRA_DOCKER_REDIS_TRANSPORT') === 'socket' ? ['host' => true, 'port' => true] : ['host' => true];
            $values[$name] = array_diff_key(config('database.redis.'.$name), $ignored);
        }

        return hash_hmac('sha256', json_encode($values, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function redisRunId(): string
    {
        try {
            foreach (config('aydra-workers.redis_connections') as $name) {
                if (! in_array(Redis::connection($name)->ping(), [true, 'PONG', '+PONG'], true)) {
                    throw new RuntimeException('Redis PING failed.');
                }
            }
            $runId = Redis::connection()->info('server')['run_id'] ?? '';
            if (is_string($runId) && preg_match('/\A[0-9a-f]{40}\z/', $runId)) {
                return $runId;
            }
        } catch (Throwable) {
            // Redis exceptions may include connection information.
        }

        throw new RuntimeException('Redis local indisponible ou authentification refusée.');
    }

    /** @param list<string> $compose @param array<string, string> $env */
    private function socketRedisRunId(array $compose, array $env): string
    {
        $script = 'password=$(cat /run/secrets/aydra_redis_password); REDISCLI_AUTH="$password" redis-cli -s /run/redis/redis.sock --raw info server | sed -n "s/^run_id://p" | tr -d "\\r"';
        $process = new Process([...$compose, 'exec', '-T', 'redis', 'sh', '-ec', $script], base_path(), $env);
        $process->setTimeout(15);
        $process->mustRun();
        $runId = trim($process->getOutput());
        if (! preg_match('/\A[0-9a-f]{40}\z/', $runId)) {
            throw new RuntimeException('Redis socket indisponible ou authentification refusée.');
        }

        return $runId;
    }

    private function assertTransportCompatible(string $project, bool $socket, bool $web): void
    {
        $process = new Process(['docker', 'ps', '--filter', 'label=com.docker.compose.project='.$project,
            '--format', '{{.Label "com.docker.compose.service"}} {{.Label "aydra.local.redis-transport"}}'], base_path());
        $process->setTimeout(15);
        $process->mustRun();
        foreach (preg_split('/\R/', trim($process->getOutput())) ?: [] as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (($parts[0] ?? '') === 'redis' && (($parts[1] ?? '') === 'socket') !== $socket) {
                throw new RuntimeException('Arrêtez d’abord les services avec le mode Redis actuellement actif.');
            }
            if (! $web && in_array($parts[0] ?? '', ['php-fpm', 'nginx'], true)) {
                throw new RuntimeException('Arrêtez d’abord le mode web Docker avec AYDRA_DOCKER_WEB=1.');
            }
        }
    }

    private function probe(): int
    {
        try {
            if (PHP_OS_FAMILY !== 'Linux' || getenv('AYDRA_DOCKER_WORKER') !== '1' || ! app()->environment('local') || tenancy()->initialized) {
                throw new RuntimeException('Sonde réservée au conteneur local.');
            }
            $this->assertLocalConfig(true);
            if (! hash_equals($this->signatureForConfig(), (string) getenv('AYDRA_CONFIG_SIGNATURE'))) {
                throw new RuntimeException('Configuration effective différente entre Windows et Docker.');
            }
            $runId = $this->redisRunId();
            $expectedRunId = getenv('AYDRA_REDIS_RUN_ID');
            if ($expectedRunId !== false && ! hash_equals($expectedRunId, $runId)) {
                throw new RuntimeException('Herd et Docker ne joignent pas la même instance Redis.');
            }
            DB::connection('mysql')->getPdo();
            foreach (['jobs', 'failed_jobs', 'cache', 'cache_locks', 'users', 'tenants'] as $table) {
                if (! Schema::connection('mysql')->hasTable($table)) {
                    throw new RuntimeException('Table centrale manquante : '.$table);
                }
            }
            if (config('queue.default') === 'redis'
                && DB::connection('mysql')->table('jobs')->whereIn('queue', ['default', 'saas-documents'])->exists()) {
                throw new RuntimeException('Drain MySQL email and document jobs before starting Horizon.');
            }
            if (! is_writable(storage_path('app/private')) || ! is_writable(storage_path('logs')) || ! is_writable(base_path('bootstrap/cache'))) {
                throw new RuntimeException('Stockage partagé ou cache non accessible en écriture.');
            }
            $this->info('OK : PHP/Laravel, configuration, Redis, MySQL central et stockage. Aucun job consommé.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error('Sonde échouée : '.$exception::class.'. Vérifiez Redis, MySQL, droits Docker, APP_KEY, .env et stockage.');

            return self::FAILURE;
        }
    }

    private function assertRedisQueuesDrained(): void
    {
        try {
            $redis = Redis::connection('queues');
            foreach (['default', 'saas-documents'] as $name) {
                $key = 'queues:'.$name;
                if ($redis->llen($key) > 0 || $redis->zcard($key.':delayed') > 0 || $redis->zcard($key.':reserved') > 0) {
                    throw new RuntimeException('Redis queues not drained.');
                }
            }
        } catch (Throwable) {
            throw new RuntimeException('Retour MySQL bloqué : vérifiez les jobs Redis disponibles, différés et réservés.');
        }
    }

    private function assertWindowsWorkersStopped(): void
    {
        $suffix = substr(hash('sha256', strtolower(base_path())), 0, 12);
        $names = ['Aydra-Provisioning-', 'Aydra-Documents-', 'Aydra-Account-Mail-', 'Aydra-Scheduler-'];
        $list = implode(',', array_map(fn (string $prefix): string => "'".$prefix.$suffix."'", $names));
        $script = '$ErrorActionPreference="Stop"; foreach ($name in @('.$list.')) { $task=Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue; if ($task -and ($task.Settings.Enabled -or $task.State -eq "Running")) { exit 9 } }; exit 0';
        $process = new Process([getenv('SystemRoot').'/System32/WindowsPowerShell/v1.0/powershell.exe', '-NoProfile', '-NonInteractive', '-Command', $script], base_path());
        $process->setTimeout(30);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('Arrêtez les anciennes tâches Windows avec php artisan aydra:local-queue stop, puis arrêtez tout worker manuel.');
        }
    }

    private function revision(string $lockHash): string
    {
        $hash = hash_init('sha256');
        hash_update($hash, $lockHash);
        foreach (['app', 'config', 'routes', 'database', 'resources', 'public', 'bootstrap', 'deployment/docker'] as $dir) {
            $paths = [];
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir), \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isFile() && ! $file->isLink() && ! str_contains(str_replace('\\', '/', $file->getPathname()), '/bootstrap/cache/')) {
                    $paths[] = $file->getPathname();
                }
            }
            sort($paths, SORT_STRING);
            foreach ($paths as $path) {
                hash_update($hash, $path);
                hash_update_file($hash, $path);
            }
        }
        // HMAC rather than exposing the environment or its plain hash as a label.
        hash_update($hash, hash_hmac('sha256', (string) file_get_contents(base_path('.env')), (string) config('app.key')));

        return hash_final($hash);
    }

    private function runProcess(array $command, array $env = [], bool $show = true, int $timeout = 420, ?string $expected = null): void
    {
        $process = new Process($command, base_path(), $env);
        $process->setTimeout($timeout);
        $process->run($show ? function (string $type, string $buffer): void { $this->output->write($buffer); } : null);
        if (! $process->isSuccessful() || ($expected !== null && trim($process->getOutput()) !== $expected)) {
            throw new RuntimeException('Échec de '.implode(' ', array_slice($command, 0, 2)).'. Vérifiez Docker Desktop en mode Linux et les messages précédents.');
        }
    }
}
