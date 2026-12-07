<?php

use App\Console\Commands\Central\LocalDockerWorkers;
use App\Console\Commands\Central\LocalProvisioningWorker;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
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

test('development and stable isolation files select distinct resources and keep the cache unvalidated', function (): void {
    $root = dirname(__DIR__, 3).'/deployment/docker/';
    $dev = Yaml::parseFile($root.'compose.dev-isolation.yml', Yaml::PARSE_CUSTOM_TAGS);
    $stable = Yaml::parseFile($root.'compose.stable-isolation.yml', Yaml::PARSE_CUSTOM_TAGS);
    $names = ['mysql-data', 'redis-data', 'storage'];
    foreach ($names as $name) {
        expect($dev['volumes'][$name]['name'])->not->toBe($stable['volumes'][$name]['name'])
            ->not->toStartWith('aydra-final-');
    }
    expect($dev['name'])->toBe('aydra-dev')->and($stable['name'])->toBe('aydra-stable');
    foreach (['php-fpm', 'horizon', 'provisioning', 'scheduler'] as $service) {
        $d = $dev['services'][$service]['environment'];
        $s = $stable['services'][$service]['environment'];
        expect($d['SESSION_COOKIE'])->toBe('aydra_dev_session')->and($s['SESSION_COOKIE'])->toBe('aydra_stable_session')
            ->and($d['REDIS_PREFIX'])->not->toBe($s['REDIS_PREFIX'])
            ->and($d['APP_URL'])->toBe('http://aydra-dev.localhost:8080')
            ->and($d['SAAS_BASE_DOMAIN'])->toBe('aydra-dev.localhost')
            ->and($s['SAAS_BASE_DOMAIN'])->toBe('aydra.localhost')
            ->and($d['AYDRA_REFERENCE_CACHE_DEPLOYMENT'])->not->toBe($s['AYDRA_REFERENCE_CACHE_DEPLOYMENT'])
            ->and($d['AYDRA_REFERENCE_CACHE_VALIDATED'])->toBe('false')
            ->and($s['AYDRA_REFERENCE_CACHE_VALIDATED'])->toBe('false')
            ->and($d['AYDRA_REFERENCE_CACHE_DIRECT_READS'])->toBe('true')
            ->and($s['AYDRA_REFERENCE_CACHE_DIRECT_READS'])->toBe('true')
            ->and($d['MAIL_MAILER'])->toBe('array');
    }
    foreach (['mysql_app_password', 'mysql_root_password', 'mysql_provisioning_password', 'redis_password'] as $secret) {
        expect($dev['secrets'][$secret]['file'])->not->toBe($stable['secrets'][$secret]['file']);
    }
});

test('configured central host is registered without exposing the stable alias in development', function (): void {
    $previousContainer = Container::getInstance();
    new Application(dirname(__DIR__, 3));
    $previousEnv = $_ENV['APP_URL'] ?? null;
    $previousServer = $_SERVER['APP_URL'] ?? null;
    $previousProcess = getenv('APP_URL');
    $previousModeEnv = $_ENV['AYDRA_ISOLATION_MODE'] ?? null;
    $previousModeServer = $_SERVER['AYDRA_ISOLATION_MODE'] ?? null;
    $previousModeProcess = getenv('AYDRA_ISOLATION_MODE');
    try {
        $_ENV['AYDRA_ISOLATION_MODE'] = $_SERVER['AYDRA_ISOLATION_MODE'] = 'dev';
        putenv('AYDRA_ISOLATION_MODE=dev');
        $_ENV['APP_URL'] = $_SERVER['APP_URL'] = 'http://aydra-dev.localhost:8080';
        putenv('APP_URL=http://aydra-dev.localhost:8080');
        $dev = require dirname(__DIR__, 3).'/config/tenancy.php';
        expect($dev['central_domains'])->toContain('aydra-dev.localhost')->not->toContain('aydra.localhost');

        $_ENV['AYDRA_ISOLATION_MODE'] = $_SERVER['AYDRA_ISOLATION_MODE'] = 'stable';
        putenv('AYDRA_ISOLATION_MODE=stable');
        $_ENV['APP_URL'] = $_SERVER['APP_URL'] = 'http://aydra.localhost';
        putenv('APP_URL=http://aydra.localhost');
        $stable = require dirname(__DIR__, 3).'/config/tenancy.php';
        expect($stable['central_domains'])->toBe(['127.0.0.1', 'localhost', 'aydra.localhost']);
    } finally {
        Container::setInstance($previousContainer);
        if ($previousEnv === null) {
            unset($_ENV['APP_URL']);
        } else {
            $_ENV['APP_URL'] = $previousEnv;
        }
        if ($previousServer === null) {
            unset($_SERVER['APP_URL']);
        } else {
            $_SERVER['APP_URL'] = $previousServer;
        }
        if ($previousProcess === false) {
            putenv('APP_URL');
        } else {
            putenv('APP_URL='.$previousProcess);
        }
        if ($previousModeEnv === null) {
            unset($_ENV['AYDRA_ISOLATION_MODE']);
        } else {
            $_ENV['AYDRA_ISOLATION_MODE'] = $previousModeEnv;
        }
        if ($previousModeServer === null) {
            unset($_SERVER['AYDRA_ISOLATION_MODE']);
        } else {
            $_SERVER['AYDRA_ISOLATION_MODE'] = $previousModeServer;
        }
        if ($previousModeProcess === false) {
            putenv('AYDRA_ISOLATION_MODE');
        } else {
            putenv('AYDRA_ISOLATION_MODE='.$previousModeProcess);
        }
    }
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
        ->and($compose['volumes']['mysql-data']['name'])->toBe('${AYDRA_FINAL_MYSQL_VOLUME:-aydra-final-mysql-data}')
        ->and($compose['volumes']['redis-data']['name'])->toBe('${AYDRA_FINAL_REDIS_VOLUME:-aydra-final-redis-data}')
        ->and($compose['volumes']['storage']['name'])->toBe('${AYDRA_FINAL_STORAGE_VOLUME:-aydra-final-laravel-storage}');
    foreach (['php-fpm', 'horizon'] as $service) {
        expect($smtp['services'][$service]['environment'])->toMatchArray([
            'MAIL_MAILER' => 'smtp', 'MAIL_SCHEME' => 'smtp', 'MAIL_HOST' => 'smtp.gmail.com',
            'MAIL_PORT' => '587', 'MAIL_REQUIRE_TLS' => 'true', 'MAIL_VERIFY_PEER' => 'true', 'MAIL_URL' => null,
            'MAIL_USERNAME' => '${AYDRA_SMTP_USERNAME:?Renseigner le compte SMTP externe}',
            'MAIL_FROM_ADDRESS' => '${AYDRA_SMTP_FROM_ADDRESS:?Renseigner l\'adresse SMTP externe}',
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
