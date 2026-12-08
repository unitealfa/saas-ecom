<?php

namespace App\Services;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/** Coordinates cache generations; callers must mark every write before it begins. */
final class ReferenceCacheGeneration
{
    private static bool $reported = false;

    public function __construct(private readonly string $directory) {}

    public static function identity(?string $deployment, string $database, string $catalog, int $schema, ?string $tenantUuid = null): ?string
    {
        if ($deployment === null || trim($deployment) === '' || $database === '' || $catalog === '' || $schema < 1 || $tenantUuid === '') {
            return null;
        }

        return hash('sha256', json_encode([$deployment, $database, $catalog, $schema, $tenantUuid], JSON_THROW_ON_ERROR));
    }

    public static function directReads(): bool
    {
        return (bool) config('central.reference_cache.direct_reads', false);
    }

    public const int CENTRAL_TTL = 2592000;

    public const int SHOP_TTL = 86400;

    public static function configured(): bool
    {
        return is_string(config('central.reference_cache.deployment'))
            && trim(config('central.reference_cache.deployment')) !== '';
    }

    public static function enabled(): bool
    {
        return self::configured() && config('central.reference_cache.validated') === true;
    }

    public static function shared(): self
    {
        return new self(base_path('storage/framework/cache/aydra-catalogs-v1/'.hash('sha256', (string) config('central.reference_cache.deployment'))));
    }

    public static function scope(Connection $connection, string $catalog, ?string $tenant = null): ?string
    {
        $name = $tenant === null ? config('tenancy.database.central_connection') : 'tenant';
        if ($connection->getName() !== $name) {
            return null;
        }

        return self::identity(config('central.reference_cache.deployment'), $connection->getDatabaseName(), $catalog, 1, $tenant);
    }

    /**
     * @param  Closure(): array<array-key, mixed>  $read
     * @param  Closure(): array<array-key, mixed>  $legacy
     * @return array<array-key, mixed>
     */
    public static function catalog(Connection $connection, string $catalog, string $key, Closure $read, Closure $legacy, ?string $tenant = null): array
    {
        if (self::directReads() || $connection->transactionLevel() > 0) {
            return $read();
        }

        if (! self::enabled() || ! $connection instanceof ReferenceCacheMySqlConnection
            || ($identity = self::scope($connection, $catalog, $tenant)) === null) {
            return $read();
        }

        $cache = self::shared();
        $ttl = $tenant === null ? self::CENTRAL_TTL : self::SHOP_TTL;

        return match (config('central.reference_cache.backend')) {
            'redis' => $cache->rememberRedis($identity, $key, $ttl, $read),
            'file' => $cache->remember($identity, $key, $ttl, $read),
            default => $read(),
        };
    }

    /**
     * @param  Closure(): array<array-key, mixed>  $read
     * @return array<array-key, mixed>
     */
    public function rememberRedis(string $identity, string $key, int $ttl, Closure $read): array
    {
        // The shared volume is the durable write fence. Redis may restore an older AOF.
        $generation = $this->readableGeneration($identity) ?? $this->generation($identity);
        if ($generation === null) {
            return $read();
        }

        $entry = 'entry:'.$identity.':'.$generation.':'.hash('sha256', $key);
        $lock = 'rebuild:'.$entry;
        try {
            $redis = Redis::connection('catalogs');
            if (! $redis instanceof PhpRedisConnection
                && ! $redis instanceof PredisConnection) {
                throw new \RuntimeException('Unsupported reference cache Redis connection.');
            }
            $raw = $redis->get($entry);
            $cached = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($cached) && $this->readableGeneration($identity) === $generation) {
                return $cached;
            }
            $owner = bin2hex(random_bytes(16));
            $acquired = $redis->set($lock, $owner, 'EX', 30, 'NX');
        } catch (Throwable) {
            $this->reportUnavailable();

            return $read();
        }
        if (! $acquired) {
            return $read();
        }

        try {
            try {
                $raw = $redis->get($entry);
                $cached = is_string($raw) ? json_decode($raw, true) : null;
                if (is_array($cached) && $this->readableGeneration($identity) === $generation) {
                    return $cached;
                }
            } catch (Throwable) {
                $this->reportUnavailable();

                return $read();
            }
            $data = $read();
            if ($this->readableGeneration($identity) !== $generation) {
                return $read();
            }
            try {
                $redis->eval(
                    "if redis.call('get', KEYS[2]) == ARGV[1] then return redis.call('set', KEYS[1], ARGV[2], 'EX', ARGV[3]) end",
                    2, $entry, $lock, $owner, json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE), $ttl,
                );
            } catch (Throwable) {
                $this->reportUnavailable();
            }

            return $this->readableGeneration($identity) === $generation ? $data : $read();
        } finally {
            try {
                $redis->eval("if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) end", 1, $lock, $owner);
            } catch (Throwable) {
                $this->reportUnavailable();
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>|null
     */
    public static function stringMap(array $data): ?array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if (! is_string($key)) {
                return null;
            }

            $result[$key] = $value;
        }

        return $result;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<array<string, mixed>>|null
     */
    public static function rows(array $data): ?array
    {
        if (! array_is_list($data)) {
            return null;
        }

        $result = [];

        foreach ($data as $row) {
            if (! is_array($row)) {
                return null;
            }

            $row = self::stringMap($row);

            if ($row === null) {
                return null;
            }

            $result[] = $row;
        }

        return $result;
    }

    private function readableGeneration(string $identity): ?string
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/D', $identity) || is_link($this->directory)) {
            return null;
        }
        $mutex = $this->directory.'/'.$identity.'.lock.mutex';
        clearstatcache(true, $mutex);
        if (file_exists($mutex) || is_link($mutex)) {
            return null;
        }
        $raw = $this->readWarmFile($this->directory.'/'.$identity.'.json');
        $state = $raw === null ? null : json_decode($raw, true);
        clearstatcache(true, $mutex);

        return ! file_exists($mutex) && ! is_link($mutex) && ($state['writers'] ?? null) === []
            && is_string($state['generation'] ?? null) && preg_match('/\A[a-f0-9]{32}\z/D', $state['generation'])
            ? $state['generation'] : null;
    }

    /**
     * @param  Closure(): array<array-key, mixed>  $read
     * @return array<array-key, mixed>
     */
    public function remember(string $identity, string $key, int $ttl, Closure $read): array
    {
        $key = hash('sha256', $key);
        $cached = $this->warmEntry($identity, $key);
        if ($cached !== null) {
            return $cached;
        }

        $snapshot = $this->locked($identity, function (array &$state) use ($identity, $key): ?array {
            if ($state['writers'] !== []) {
                return null;
            }

            $path = $this->entry($identity, $state['generation'], $key);
            clearstatcache(true, $path);
            $entry = is_file($path) && ! is_link($path)
                ? json_decode((string) file_get_contents($path), true)
                : null;

            return [$state['generation'], is_array($entry['data'] ?? null) && is_int($entry['expires'] ?? null) && $entry['expires'] > time()
                ? $entry['data'] : null];
        });
        if ($snapshot === null) {
            return $read();
        }
        [$generation, $cached] = $snapshot;
        if ($cached !== null) {
            return $cached;
        }

        $data = $read();
        $current = $this->locked($identity, function (array &$state) use ($identity, $generation, $key, $ttl, $data): bool {
            if ($state['writers'] !== [] || $state['generation'] !== $generation) {
                return false;
            }
            $this->replace($this->entry($identity, $generation, $key), json_encode([
                'expires' => time() + $ttl,
                'data' => $data,
            ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return true;
        });

        return $current === false ? $read() : $data;
    }

    /** @return array<array-key, mixed>|null */
    private function warmEntry(string $identity, string $key): ?array
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/D', $identity) || is_link($this->directory)) {
            return null;
        }

        $metadata = $this->directory.'/'.$identity.'.json';
        $mutex = $this->directory.'/'.$identity.'.lock.mutex';
        clearstatcache(true, $mutex);
        if (is_dir($mutex)) {
            return null;
        }

        $version = $this->readWarmFile($metadata);
        $state = $version === null ? null : json_decode($version, true);
        if (($state['writers'] ?? null) !== [] || ! is_string($state['generation'] ?? null)
            || ! preg_match('/\A[a-f0-9]{32}\z/D', $state['generation'])) {
            return null;
        }

        $path = $this->entry($identity, $state['generation'], $key);
        $raw = $this->readWarmFile($path);
        $entry = $raw === null ? null : json_decode($raw, true);
        if (! is_array($entry['data'] ?? null) || ! is_int($entry['expires'] ?? null) || $entry['expires'] <= time()) {
            return null;
        }

        clearstatcache(true, $mutex);

        return ! is_dir($mutex) && $this->readWarmFile($metadata) === $version ? $entry['data'] : null;
    }

    private function readWarmFile(string $path): ?string
    {
        clearstatcache(true, $path);
        if (is_link($path) || ! is_file($path)) {
            return null;
        }

        // The file can disappear between is_file() and opening it.
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            $contents = file_get_contents($path);
        } finally {
            restore_error_handler();
        }
        if ($contents !== false) {
            return $contents;
        }

        clearstatcache(true, $path);
        if (is_file($path)) {
            $this->reportUnavailable();
        }

        return null;
    }

    public function prune(bool $dryRun): int
    {
        if (is_link($this->directory)) {
            return 0;
        }
        $count = 0;
        foreach (glob($this->directory.'/*') ?: [] as $path) {
            if (! preg_match('/\A([a-f0-9]{64})\.(?:([a-f0-9]{32})\.[a-f0-9]{64}\.entry(?:\.[a-f0-9]{32}\.tmp)?|json\.[a-f0-9]{32}\.tmp)\z/D', basename($path), $parts)) {
                continue;
            }
            $count += (int) $this->locked($parts[1], function (array &$state) use ($path, $parts, $dryRun): bool {
                clearstatcache(true, $path);
                if ($state['writers'] !== [] || is_link($path) || ! is_file($path)) {
                    return false;
                }
                // replace() creates and renames its temporary files under this same mutex.
                if (str_ends_with($path, '.tmp')) {
                    return $dryRun || unlink($path);
                }
                if (! isset($parts[2])) {
                    return false;
                }
                $entry = json_decode((string) file_get_contents($path), true);
                if ($state['generation'] === $parts[2] && (! is_int($entry['expires'] ?? null) || $entry['expires'] > time())) {
                    return false;
                }

                return $dryRun || unlink($path);
            }, initialize: false);
        }

        if (function_exists('app') && app()->bound('config') && config('central.reference_cache.backend') === 'redis') {
            $pruneIdentity = hash('sha256', 'aydra-reference-prune');
            $count += (int) $this->locked($pruneIdentity, function () use ($dryRun, $pruneIdentity): int {
                $count = 0;
                $checkpoint = $this->directory.'/.prune.cursor';
                if (is_link($checkpoint)) {
                    return 0;
                }
                $last = is_file($checkpoint) ? trim((string) file_get_contents($checkpoint)) : '';
                $identities = [];
                foreach (glob($this->directory.'/*.json') ?: [] as $metadata) {
                    $identity = pathinfo($metadata, PATHINFO_FILENAME);
                    if ($identity !== $pruneIdentity && preg_match('/\A[a-f0-9]{64}\z/D', $identity)) {
                        $identities[] = $identity;
                    }
                }
                sort($identities, SORT_STRING);
                $after = array_values(array_filter($identities, static fn (string $id): bool => strcmp($id, $last) > 0));
                $before = array_values(array_filter($identities, static fn (string $id): bool => strcmp($id, $last) <= 0));
                foreach (array_slice([...$after, ...$before], 0, 100) as $identity) {
                    $count += $this->pruneRedisScope($identity, $dryRun);
                    if (! $dryRun) {
                        $this->replace($checkpoint, $identity);
                    }
                }

                return $count;
            });
        }

        return $count;
    }

    public function pruneRedisScope(string $identity, bool $dryRun = true): int
    {
        return (int) $this->locked($identity, function (array &$state) use ($identity, $dryRun): int {
            if ($state['writers'] !== []) {
                return 0;
            }
            try {
                $connection = Redis::connection('catalogs');
                $client = $connection->client();
                $prefix = (string) $client->getOption(\Redis::OPT_PREFIX);
                $checkpoint = $this->directory.'/'.$identity.'.scan.cursor';
                if (is_link($checkpoint)) {
                    return 0;
                }
                $saved = is_file($checkpoint) ? trim((string) file_get_contents($checkpoint)) : '';
                $cursor = ctype_digit($saved) ? (int) $saved : null;
                $keys = $client->scan($cursor, $prefix.'entry:'.$identity.':*', 100);
                $count = 0;
                foreach ($keys ?: [] as $key) {
                    $pattern = '/\A'.preg_quote($prefix, '/').'entry:'.preg_quote($identity, '/').':([a-f0-9]{32}):[a-f0-9]{64}\z/D';
                    if (! preg_match($pattern, $key, $match) || $match[1] === $state['generation']) {
                        continue;
                    }
                    $lock = $prefix.'rebuild:'.substr($key, strlen($prefix));
                    if ($client->rawCommand('EXISTS', $lock)) {
                        continue;
                    }
                    $count += $dryRun ? 1 : (int) $client->rawCommand('UNLINK', $key);
                }

                if (! $dryRun) {
                    $this->replace($checkpoint, (string) ($cursor ?? 0));
                }

                return $count;
            } catch (Throwable) {
                $this->reportUnavailable();

                return 0;
            }
        }, initialize: false);
    }

    /** Call only after verifying all processes using this namespace have stopped. */
    public function recoverOffline(string $identity): bool
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/D', $identity) || ! is_dir($this->directory) || is_link($this->directory)) {
            return false;
        }

        $lockPath = $this->directory.'/'.$identity.'.lock';
        $mutex = $lockPath.'.mutex';
        $metadata = $this->directory.'/'.$identity.'.json';
        if (is_link($lockPath) || is_link($metadata) || is_link($mutex)
            || (! is_file($lockPath) && ! is_dir($mutex))) {
            return false;
        }
        if (! is_dir($mutex) && ! @mkdir($mutex, 0700)) {
            return false;
        }

        try {
            if (scandir($mutex) !== ['.', '..']) {
                return false;
            }
            $lock = fopen($lockPath, 'c+b');
            if ($lock === false) {
                return false;
            }
            try {
                $stat = fstat($lock);
                if ($stat === false) {
                    return false;
                }
                if ($stat['size'] === 0 && (fwrite($lock, 'initialized') !== 11 || ! fflush($lock) || ! fsync($lock))) {
                    return false;
                }
            } finally {
                fclose($lock);
            }

            $this->replace($metadata, json_encode([
                'generation' => bin2hex(random_bytes(16)),
                'writers' => [],
            ], JSON_THROW_ON_ERROR));

            return @rmdir($mutex);
        } catch (Throwable) {
            $this->reportUnavailable();

            return false;
        }
    }

    private function entry(string $identity, string $generation, string $key): string
    {
        return $this->directory.'/'.$identity.'.'.$generation.'.'.$key.'.entry';
    }

    private function replace(string $path, string $data): void
    {
        $temporary = $path.'.'.bin2hex(random_bytes(16)).'.tmp';
        $file = fopen($temporary, 'xb');
        if ($file === false) {
            throw new \RuntimeException('Reference cache temporary file unavailable.');
        }

        try {
            try {
                if (fwrite($file, $data) !== strlen($data) || ! fflush($file) || ! fsync($file)) {
                    throw new \RuntimeException('Reference cache write failed.');
                }
            } finally {
                fclose($file);
            }
            if (! rename($temporary, $path)) {
                throw new \RuntimeException('Reference cache replacement failed.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public function begin(string $identity): ?string
    {
        $token = bin2hex(random_bytes(16));

        return $this->locked($identity, function (array &$state) use ($token): string {
            $state['writers'][] = $token;

            return $token;
        }, writer: true);
    }

    public function finish(string $identity, string $token): bool
    {
        return $this->locked($identity, function (array &$state) use ($token): bool {
            $index = array_search($token, $state['writers'], true);
            if ($index === false) {
                return false;
            }

            unset($state['writers'][$index]);
            $state['writers'] = array_values($state['writers']);
            $state['generation'] = bin2hex(random_bytes(16));

            return true;
        }, writer: true) === true;
    }

    public function generation(string $identity): ?string
    {
        return $this->locked($identity, static fn (array &$state): ?string => $state['writers'] === [] ? $state['generation'] : null);
    }

    private function tryAcquireMutex(string $mutex): bool
    {
        clearstatcache(true, $mutex);
        if (is_dir($mutex)) {
            return false;
        }

        $contention = false;
        set_error_handler(static function (int $level, string $message) use (&$contention): bool {
            // Another process can create and release the mutex before we can stat it again.
            $contention = $message === 'mkdir(): File exists';

            return true;
        }, E_WARNING);
        try {
            $acquired = mkdir($mutex, 0700);
        } finally {
            restore_error_handler();
        }
        if (! $acquired) {
            clearstatcache(true, $mutex);
            if (! $contention || (file_exists($mutex) && ! is_dir($mutex))) {
                $this->reportUnavailable();
            }
        }

        return $acquired;
    }

    private function locked(string $identity, Closure $operation, bool $initialize = true, bool $writer = false): mixed
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/D', $identity)) {
            return null;
        }

        try {
            if (! is_dir($this->directory) && ! mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
                return null;
            }
            $lockPath = $this->directory.DIRECTORY_SEPARATOR.$identity.'.lock';
            if (is_link($this->directory) || is_link($lockPath) || (! $initialize && ! is_file($lockPath))) {
                return null;
            }
            $mutex = $lockPath.'.mutex';
            $deadline = hrtime(true) + ($writer ? 3_000_000_000 : 100_000_000);
            while (! $this->tryAcquireMutex($mutex)) {
                if (hrtime(true) >= $deadline || is_link($mutex)) {
                    return null;
                }
                usleep(10000);
            }

            $lock = null;
            try {
                $lock = fopen($lockPath, 'c+b');
                if ($lock === false) {
                    return null;
                }
                $metadata = $this->directory.DIRECTORY_SEPARATOR.$identity.'.json';
                clearstatcache(true, $metadata);
                if (is_link($metadata) || is_link($this->directory.DIRECTORY_SEPARATOR.$identity.'.lock')) {
                    return null;
                }
                if (file_exists($metadata)) {
                    $state = json_decode((string) file_get_contents($metadata), true, flags: JSON_THROW_ON_ERROR);
                    if (! is_array($state) || ! is_string($state['generation'] ?? null)
                        || ! preg_match('/\A[a-f0-9]{32}\z/D', $state['generation'])
                        || ! is_array($state['writers'] ?? null)
                        || array_filter($state['writers'], static fn ($writer): bool => ! is_string($writer) || ! preg_match('/\A[a-f0-9]{32}\z/D', $writer))) {
                        return null;
                    }
                } else {
                    $stat = fstat($lock);
                    if (! $initialize || $stat === false || $stat['size'] !== 0) {
                        return null;
                    }
                    $state = ['generation' => bin2hex(random_bytes(16)), 'writers' => []];
                }
                $before = $state;
                $result = $operation($state);
                $stat = fstat($lock);
                if ($stat === false) {
                    return null;
                }
                if ($stat['size'] === 0) {
                    if (fwrite($lock, 'initialized') !== 11 || ! fflush($lock) || ! fsync($lock)) {
                        return null;
                    }
                }
                if ($state !== $before || ! file_exists($metadata)) {
                    $this->replace($metadata, json_encode($state, JSON_THROW_ON_ERROR));
                }

                return $result;
            } finally {
                if (is_resource($lock)) {
                    fclose($lock);
                }
                if (! @rmdir($mutex)) {
                    $this->reportUnavailable();
                }
            }
        } catch (Throwable) {
            $this->reportUnavailable();

            return null;
        }
    }

    private function reportUnavailable(): void
    {
        if (function_exists('app') && app()->bound('log') && ! self::$reported) {
            self::$reported = true;
            try {
                Log::warning('Reference cache storage unavailable.');
            } catch (Throwable) {
                // Cache failure must not prevent reads.
            }
        }
    }
}
