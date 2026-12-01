<?php

use App\Console\Commands\Central\LocalDockerWorkers;

test('the local compose definition keeps the three independent queues and one scheduler', function (): void {
    $compose = json_decode(file_get_contents(dirname(__DIR__, 3).'/deployment/docker/compose.yml'), true, flags: JSON_THROW_ON_ERROR);
    expect($compose['services']['provisioning']['command'])->toContain('central-provisioning', '--queue=tenant-provisioning', '--timeout=300')
        ->and($compose['services']['documents']['command'])->toContain('--queue=saas-documents', '--tries=1')
        ->and($compose['services']['account-mail']['command'])->toContain('--queue=default', '--tries=3')
        ->and($compose['services']['scheduler']['command'])->toContain('schedule:work');
    foreach (['provisioning', 'documents', 'account-mail', 'scheduler'] as $name) {
        expect($compose['services'][$name]['restart'])->toBe('unless-stopped')
            ->and($compose['services'][$name]['volumes'][0]['read_only'])->toBeTrue();
    }
    expect(class_exists(LocalDockerWorkers::class))->toBeTrue();
});

test('the dependency volume is isolated and workers probe before reporting readiness', function (): void {
    $compose = json_decode(file_get_contents(dirname(__DIR__, 3).'/deployment/docker/compose.yml'), true, flags: JSON_THROW_ON_ERROR);
    foreach (['dependencies', 'provisioning', 'documents', 'account-mail', 'scheduler', 'horizon'] as $name) {
        $service = $compose['services'][$name];
        $vendor = collect($service['volumes'])->firstWhere('source', 'vendor');
        expect($vendor['volume']['nocopy'])->toBeTrue();
        if ($name !== 'dependencies') {
            expect($service['entrypoint'][2])->toContain('aydra:docker-workers probe', 'touch /tmp/aydra-ready', 'exec "$@"');
        }
    }
});

test('local Redis uses loopback, persistent storage and authenticated health checks', function (): void {
    $compose = json_decode(file_get_contents(dirname(__DIR__, 3).'/deployment/docker/compose.yml'), true, flags: JSON_THROW_ON_ERROR);
    $redis = $compose['services']['redis'];

    expect($redis['image'])->toMatch('/^redis:8\.\d+\.\d+-alpine$/')
        ->and($redis['ports'])->toBe(['127.0.0.1:6379:6379'])
        ->and($redis['mem_limit'])->toBe('384m')
        ->and($redis['volumes'])->toBe(['redis-data:/data'])
        ->and($compose['volumes'])->toHaveKey('redis-data')
        ->and($redis['secrets'])->toBe(['aydra_redis_password'])
        ->and($compose['secrets']['aydra_redis_password']['file'])->toBe('../../storage/app/private/aydra-redis.password')
        ->and($redis['entrypoint'][2])->toContain('sha256sum', '--aclfile', '--appendonly yes', '--maxmemory 128mb', '--maxmemory-policy noeviction')
        ->and($redis['healthcheck']['test'][1])->toContain('REDISCLI_AUTH', 'redis-cli --raw ping', '= PONG');
    foreach (['provisioning', 'documents', 'account-mail', 'scheduler'] as $name) {
        expect($compose['services'][$name]['environment']['REDIS_HOST'])->toBe('redis')
            ->and($compose['services'][$name]['depends_on']['redis']['condition'])->toBe('service_healthy');
    }
});

test('Redis connections have distinct default databases while MySQL drivers stay selected', function (): void {
    $root = dirname(__DIR__, 3);
    $workers = require $root.'/config/aydra-workers.php';
    $database = require $root.'/config/database.php';
    $environment = file_get_contents($root.'/.env.example');

    expect(array_map(fn (string $name): int => (int) $database['redis'][$name]['database'], $workers['redis_connections']))
        ->toBe([0, 1, 2, 3, 4, 5, 6, 7, 8])
        ->and($environment)->toContain('QUEUE_CONNECTION=database', 'SESSION_DRIVER=database', 'CACHE_STORE=database');
});

test('Horizon keeps the independent worker timeouts and document attempts', function (): void {
    $config = require dirname(__DIR__, 3).'/config/horizon.php';
    expect($config['defaults']['account-mail'])->toMatchArray(['queue' => ['default'], 'timeout' => 60, 'tries' => 3])
        ->and($config['defaults']['documents'])->toMatchArray(['queue' => ['saas-documents'], 'timeout' => 60, 'tries' => 1])
        ->and($config['defaults'])->not->toHaveKey('provisioning')
        ->and($config['middleware'])->toContain('auth:central', 'verified');
});

test('experimental socket mode remains isolated from the default TCP configuration', function (): void {
    $root = dirname(__DIR__, 3).'/deployment/docker/';
    $socket = file_get_contents($root.'compose.socket.yml');
    $web = file_get_contents($root.'compose.web.yml');
    $dockerfile = file_get_contents($root.'Dockerfile.web');
    $nginx = file_get_contents($root.'nginx-local.conf');

    expect($socket)->toContain('ports: !reset []', '--port 0', '--unixsocket /run/redis/redis.sock',
        '--unixsocketperm 770', 'REDIS_PORT: \'0\'', 'REDISCLI_AUTH', 'redis-socket:/run/redis',
        'horizon: *socket-client', 'provisioning: &socket-client', 'scheduler: *socket-client', 'php-fpm: *socket-client')
        ->not->toContain('777', 'FLUSHALL', 'FLUSHDB')
        ->and($web)->toContain('127.0.0.1:80:80', 'host.docker.internal', 'www-data', 'aydra:docker-workers probe')
        ->and($dockerfile)->toContain('php:8.5-fpm-bookworm', 'opcache', 'usermod -a -G aydra-redis www-data', 'clear_env = no')
        ->and($nginx)->toContain('fastcgi_param HTTP_HOST $http_host', 'fastcgi_pass php-fpm:9000');
});

test('image source mode excludes secrets and shares one snapshot without mounting the source tree', function (): void {
    $root = dirname(__DIR__, 3).'/deployment/docker/';
    $ignore = file_get_contents($root.'Dockerfile.snapshot.dockerignore');
    $images = file_get_contents($root.'Dockerfile.image');
    $compose = file_get_contents($root.'compose.image.yml');

    expect($ignore)->toContain('**/.env', '**/.env.*', '**/*.pem', '**/*.key', 'public/storage', 'bootstrap/cache/**')
        ->and($images)->toContain('FROM ${AYDRA_SOURCE_IMAGE} AS source', 'COPY --from=source /snapshot/')
        ->and($compose)->toContain('volumes: !override', 'source: ../../.env', 'source: ../../storage', 'source: vendor')
        ->not->toContain('source: ../..'."\n", 'target: /app'."\n");
});
