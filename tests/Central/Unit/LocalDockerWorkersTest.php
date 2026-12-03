<?php

use App\Console\Commands\Central\LocalDockerWorkers;
use App\Console\Commands\Central\LocalProvisioningWorker;
use Symfony\Component\Yaml\Yaml;

function finalDockerSection(string $name): string
{
    $compose = file_get_contents(dirname(__DIR__, 3).'/deployment/docker/compose.final.yml');
    preg_match('/^  '.preg_quote($name, '/').':[^\n]*\n(.*?)(?=^  [a-z][a-z-]*:|^networks:|\z)/ms', $compose, $matches);

    return $matches[1] ?? throw new LogicException('Service Docker absent : '.$name);
}

test('the final Docker configuration uses seven isolated services and persistent volumes', function (): void {
    $compose = file_get_contents(dirname(__DIR__, 3).'/deployment/docker/compose.final.yml');
    $services = explode("\nnetworks:", explode("\nservices:", $compose, 2)[1], 2)[0];
    preg_match_all('/^  ([a-z][a-z-]*):/m', $services, $matches);
    expect($matches[1])->toBe(['nginx', 'php-fpm', 'mysql', 'redis', 'horizon', 'provisioning', 'scheduler'])
        ->and(finalDockerSection('nginx'))->toContain('127.0.0.1:${AYDRA_FINAL_HTTP_PORT:-8080}:80', 'networks: [frontend, backend]')
        ->and(finalDockerSection('mysql'))->not->toContain('ports:')->toContain('networks: [backend]', 'mysql-data:/var/lib/mysql')
        ->and(finalDockerSection('redis'))->not->toContain('ports:')->toContain('networks: [backend]', 'redis-data:/data')
        ->and($compose)->toContain('internal: true', 'aydra-final-mysql-data', 'aydra-final-redis-data', 'aydra-final-laravel-storage', 'storage:/app/storage')
        ->and(class_exists(LocalDockerWorkers::class))->toBeTrue();
});

test('Redis authentication, queues and SQL credentials remain separated', function (): void {
    $compose = file_get_contents(dirname(__DIR__, 3).'/deployment/docker/compose.final.yml');
    $redis = finalDockerSection('redis');
    expect($redis)->toContain('--aclfile', '--appendonly yes', '--appendfsync everysec', '--maxmemory-policy noeviction', 'REDISCLI_AUTH')
        ->and($compose)->toContain('secrets: [mysql_app_password, redis_password]', 'secrets: [mysql_provisioning_password, redis_password]', "user: '82:82'", 'no-new-privileges:true')
        ->and(finalDockerSection('horizon'))->toContain('horizon', 'aydra:horizon-health')
        ->and(finalDockerSection('provisioning'))->toContain('central-provisioning', '--queue=tenant-provisioning', '--timeout=300', '--tries=3')
        ->and(finalDockerSection('scheduler'))->toContain('schedule:work');
});

test('Redis keeps nine distinct connections and Horizon queue settings', function (): void {
    $root = dirname(__DIR__, 3);
    $workers = require $root.'/config/aydra-workers.php';
    $database = require $root.'/config/database.php';
    $horizon = require $root.'/config/horizon.php';
    expect(array_map(fn (string $name): int => (int) $database['redis'][$name]['database'], $workers['redis_connections']))
        ->toBe([0, 1, 2, 3, 4, 5, 6, 7, 8])
        ->and($horizon['defaults']['account-mail'])->toMatchArray(['queue' => ['default'], 'timeout' => 60, 'tries' => 3])
        ->and($horizon['defaults']['documents'])->toMatchArray(['queue' => ['saas-documents'], 'timeout' => 60, 'tries' => 1])
        ->and($horizon['defaults'])->not->toHaveKey('provisioning')
        ->and($horizon['middleware'])->toContain('auth:central', 'verified');
});

test('build contexts exclude secrets and catalog fallback stays configurable', function (): void {
    $root = dirname(__DIR__, 3).'/deployment/docker/';
    $compose = file_get_contents($root.'compose.final.yml');
    foreach (['Dockerfile.alpine.dockerignore', 'Dockerfile.tests.dockerignore'] as $name) {
        expect(file_get_contents($root.$name))->toContain('**/.env', '**/.env.*', '**/*.pem', '**/*.key', 'public/storage', 'bootstrap/cache/**');
    }
    expect($compose)->toContain('AYDRA_REFERENCE_CACHE_BACKEND: redis')
        ->not->toContain('AYDRA_REFERENCE_CACHE_DIRECT_READS:', 'target: /app/vendor', 'source: ../..');
    expect(file_get_contents($root.'compose.smtp.yml'))->toContain('MAIL_REQUIRE_TLS:', 'MAIL_VERIFY_PEER:', 'gmail_password', 'smtp-egress');
});

test('the test environment uses isolated loopback services without published ports', function (): void {
    $compose = file_get_contents(dirname(__DIR__, 3).'/deployment/docker/compose.tests.yml');
    expect($compose)->toContain('network_mode: none', 'network_mode: service:mysql', '127.0.0.1', "'16379'", "AYDRA_TEST_REDIS_PORT: '16379'", '/var/lib/mysql')
        ->not->toContain('ports:', 'aydra-final-mysql-data', 'aydra-final-redis-data', 'aydra-final-laravel-storage');
});

test('the final Compose files enforce actual security configuration', function (): void {
    $root = dirname(__DIR__, 3).'/deployment/docker/';
    $compose = Yaml::parseFile($root.'compose.final.yml');
    $smtp = Yaml::parseFile($root.'compose.smtp.yml');
    $tests = Yaml::parseFile($root.'compose.tests.yml');
    expect($compose['networks']['backend']['internal'])->toBeTrue()
        ->and($compose['services']['mysql']['networks'])->toBe(['backend'])
        ->and($compose['services']['mysql']['environment']['MYSQL_ROOT_HOST'])->toBe('localhost')
        ->and($compose['services']['redis']['networks'])->toBe(['backend'])
        ->and($compose['services']['mysql'])->not->toHaveKey('ports')
        ->and($compose['services']['redis'])->not->toHaveKey('ports')
        ->and($compose['services']['redis']['mem_limit'])->toBe('${AYDRA_FINAL_REDIS_CONTAINER_MEMORY:-384m}')
        ->and($compose['services']['redis']['entrypoint'][2])->toContain('--maxmemory ${AYDRA_FINAL_REDIS_MAXMEMORY:-128mb}', '--appendfsync everysec', '--maxmemory-policy noeviction')
        ->and($compose['services']['php-fpm']['depends_on']['redis']['condition'])->toBe('service_healthy')
        ->and($compose['services']['php-fpm']['depends_on']['mysql']['condition'])->toBe('service_healthy')
        ->and($compose['services']['provisioning']['secrets'])->toBe(['mysql_provisioning_password', 'redis_password'])
        ->and($compose['services']['horizon']['secrets'])->toBe(['mysql_app_password', 'redis_password'])
        ->and($compose['services']['horizon']['user'])->toBe('82:82')
        ->and($compose['services']['provisioning']['user'])->toBe('82:82')
        ->and($compose['services']['php-fpm']['environment']['MAIL_MAILER'])->toBe('log')
        ->and($compose['volumes']['mysql-data']['name'])->toBe('aydra-final-mysql-data')
        ->and($compose['volumes']['redis-data']['name'])->toBe('aydra-final-redis-data')
        ->and($compose['volumes']['storage']['name'])->toBe('aydra-final-laravel-storage');
    foreach (['php-fpm', 'horizon'] as $service) {
        expect($smtp['services'][$service]['environment'])->toMatchArray([
            'MAIL_MAILER' => 'smtp', 'MAIL_SCHEME' => 'smtp', 'MAIL_HOST' => 'smtp.gmail.com',
            'MAIL_PORT' => '587', 'MAIL_REQUIRE_TLS' => 'true', 'MAIL_VERIFY_PEER' => 'true', 'MAIL_URL' => null,
        ])->and($smtp['services'][$service]['secrets'])->toContain('gmail_password')
            ->and($smtp['services'][$service]['networks'])->toContain('backend', 'smtp-egress');
    }
    expect($tests['services']['mysql']['network_mode'])->toBe('none')
        ->and($tests['services']['mysql']['environment']['MYSQL_ROOT_HOST'])->toBe('127.0.0.1')
        ->and($tests['services']['redis']['network_mode'])->toBe('service:mysql')
        ->and($tests['services']['tests']['network_mode'])->toBe('service:mysql')
        ->and($tests['services']['tests']['environment']['AYDRA_TEST_REDIS_PORT'])->toBe('16379');
    foreach ($tests['services'] as $service) {
        expect($service)->not->toHaveKey('ports');
    }
    expect(file_get_contents(dirname(__DIR__, 3).'/artisan'))->not->toContain('aydra:docker-workers', 'auto-start');
    expect(file_get_contents($root.'aydra-with-secrets.sh'))->toContain('test "${MAIL_REQUIRE_TLS:-}" = true', 'test "${MAIL_VERIFY_PEER:-}" = true', 'unset MAIL_URL');
});

test('Windows workers refuse an active or unverifiable Docker engine', function (): void {
    expect(LocalProvisioningWorker::dockerResultIsSafe(false, ''))->toBeFalse()
        ->and(LocalProvisioningWorker::dockerResultIsSafe(true, "container-id\n"))->toBeFalse()
        ->and(LocalProvisioningWorker::dockerResultIsSafe(true, ''))->toBeTrue();
});
