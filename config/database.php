<?php

use Illuminate\Support\Str;
use Pdo\Mysql;

$sslCa = env('MYSQL_ATTR_SSL_CA');
$sslRequired = (bool) env('MYSQL_SSL_REQUIRED', false);

if ($sslRequired && (! is_string($sslCa) || $sslCa === '')) {
    throw new InvalidArgumentException('MYSQL_ATTR_SSL_CA is required when MYSQL_SSL_REQUIRED is enabled.');
}

if (is_string($sslCa) && $sslCa !== '' && (! is_file($sslCa) || ! is_readable($sslCa))) {
    throw new InvalidArgumentException('MYSQL_ATTR_SSL_CA must reference a readable CA certificate file.');
}

$mysqlOptions = extension_loaded('pdo_mysql') && is_string($sslCa) && $sslCa !== ''
    ? [Mysql::ATTR_SSL_CA => $sslCa, Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true]
    : [];

$localDocker = env('APP_ENV') === 'local' && (env('AYDRA_LOCAL_WORKERS') === 'docker' || (string) env('AYDRA_DOCKER_WORKER') === '1');
$redisPassword = env('REDIS_PASSWORD');
if ($localDocker) {
    $passwordFile = base_path('storage/app/private/aydra-redis.password');
    $redisPassword = is_file($passwordFile) && is_readable($passwordFile) ? trim((string) file_get_contents($passwordFile)) : null;
}

$redisConnection = [
    'url' => env('REDIS_URL'),
    'host' => env('REDIS_HOST', '127.0.0.1'),
    'username' => env('REDIS_USERNAME'),
    'password' => $redisPassword,
    'port' => env('REDIS_PORT', '6379'),
    'timeout' => 2.0,
    'read_timeout' => 5.0,
    'max_retries' => env('REDIS_MAX_RETRIES', 3),
    'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
    'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
    'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
];
$redisPrefix = env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'laravel')).'-database-');
$redisDatabases = [
    'default' => env('REDIS_DB', '0'),
    'cache' => env('REDIS_CACHE_DB', '1'),
    'sessions' => env('REDIS_SESSIONS_DB', '2'),
    'queues' => env('REDIS_QUEUES_DB', '3'),
    'locks' => env('REDIS_LOCKS_DB', '4'),
    'permissions' => env('REDIS_PERMISSIONS_DB', '5'),
    'rate_limiter' => env('REDIS_RATE_LIMITER_DB', '6'),
    'catalogs' => env('REDIS_CATALOGS_DB', '7'),
    'horizon_meta' => env('REDIS_HORIZON_DB', '8'),
];
if ($localDocker) {
    $numbers = array_map(
        static fn (mixed $value): int|false => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 15]]),
        $redisDatabases,
    );
    if (in_array(false, $numbers, true) || count(array_unique($numbers)) !== count($numbers) || $redisConnection['url']) {
        throw new InvalidArgumentException('Local Docker requires distinct Redis databases and no REDIS_URL.');
    }
}
$redisConnections = [];
foreach ($redisDatabases as $name => $database) {
    $redisConnections[$name] = [...$redisConnection, 'database' => $database];
    if ($name !== 'default') {
        $prefix = $redisPrefix.$name.':';
        $redisConnections[$name]['prefix'] = $name === 'permissions' ? env('REDIS_PERMISSIONS_PREFIX', $prefix) : $prefix;
    }
}

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('DB_CONNECTION', 'mysql'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Below are all of the database connections defined for your application.
    | An example configuration is provided for each database system which
    | is supported by Laravel. You're free to add / remove connections.
    |
    */

    'connections' => [

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => $mysqlOptions,
        ],

        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => $mysqlOptions,
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'false'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as Memcached. You may define your connection settings here.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => $redisPrefix,
            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        ...$redisConnections,

    ],

];
