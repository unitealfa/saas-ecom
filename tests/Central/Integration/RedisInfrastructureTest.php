<?php

use App\Enums\Central\Users\StatusEnum;
use App\Jobs\Central\ProvisionTenantDatabase;
use App\Jobs\Central\SendSaasDocumentJob;
use App\Models\Central\Permissions\Permission;
use App\Models\Central\Roles\Role;
use App\Models\User;
use App\Services\Central\Console\OwnedScheduleMutex;
use App\Services\ReferenceCacheGeneration;
use Database\Seeders\Central\AuthorizationSeeder;
use Illuminate\Cache\RateLimiter;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Horizon;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

pest()->extend(TestCase::class);

test('tenant provisioning keeps transactional MySQL dispatch when other queues use Redis', function (): void {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    config(['queue.default' => 'redis']);
    expect(config('queue.connections.central-provisioning.driver'))->toBe('database');
    $before = DB::table('jobs')->count();
    DB::beginTransaction();
    ProvisionTenantDatabase::dispatch(1)->beforeCommit();
    expect(DB::table('jobs')->where('queue', 'tenant-provisioning')->count())->toBe(1);
    DB::rollBack();
    expect(DB::table('jobs')->count())->toBe($before);
});

test('Redis holds delayed work and a previously expired scheduler owner cannot release its successor', function (): void {
    $this->useIsolatedRedis();
    Queue::connection('redis')->later(60, new SendSaasDocumentJob(1), '', 'saas-documents');
    $redis = Redis::connection('queues');
    expect($redis->llen('queues:saas-documents'))->toBe(0)
        ->and($redis->zcard('queues:saas-documents:delayed'))->toBe(1);

    $mutex = app(OwnedScheduleMutex::class)->useStore('redis-locks');
    $event = new Event($mutex, 'test:event');
    $store = Cache::store('redis-locks');
    expect($mutex->create($event))->toBeTrue();
    $store->lock($event->mutexName())->forceRelease();
    $successor = $store->lock($event->mutexName(), 60);
    expect($successor->acquire())->toBeTrue();
    $mutex->forget($event);
    expect($successor->isOwnedByCurrentProcess())->toBeTrue();
    $successor->release();
});

test('Redis reconstruction rotates the cache and a previous lock owner cannot publish or unlock', function (): void {
    $this->useIsolatedRedis();
    config(['central.reference_cache.deployment' => 'test-'.bin2hex(random_bytes(12))]);
    $cache = ReferenceCacheGeneration::shared();
    $identity = hash('sha256', 'scope');
    $generation = $cache->generation($identity);
    $key = 'entry:'.$identity.':'.$generation.':'.hash('sha256', 'test');
    $lock = 'rebuild:'.$key;
    $redis = Redis::connection('catalogs');
    $cache->rememberRedis($identity, 'test', 2592000, function () use ($redis, $lock): array {
        $redis->expire($lock, 0);
        $redis->set($lock, 'next-owner', 'EX', 30, 'NX');

        return ['old'];
    });
    expect($redis->get($lock))->toBe('next-owner')->and($redis->exists($key))->toBe(0);
    $redis->del($lock);
    expect($cache->rememberRedis($identity, 'test', 2592000, fn () => ['new']))->toBe(['new'])
        ->and($redis->ttl($key))->toBeGreaterThan(2591990);

    $token = $cache->begin($identity);
    expect($cache->rememberRedis($identity, 'test', 2592000, fn () => ['database']))->toBe(['database']);
    expect($cache->finish($identity, $token))->toBeTrue()
        ->and($cache->rememberRedis($identity, 'test', 2592000, fn () => ['after commit']))->toBe(['after commit']);
});

test('Redis cleanup removes an obsolete generation and keeps the active entry', function (): void {
    $this->useIsolatedRedis();
    config(['central.reference_cache.deployment' => 'test-'.bin2hex(random_bytes(12))]);
    $cache = ReferenceCacheGeneration::shared();
    $identity = hash('sha256', 'cleanup');
    $started = microtime(true);
    $old = $cache->generation($identity);
    $cache->rememberRedis($identity, 'test', 3600, fn () => ['old']);
    $token = $cache->begin($identity);
    expect($cache->finish($identity, $token))->toBeTrue();
    $current = $cache->generation($identity);
    $cache->rememberRedis($identity, 'test', 3600, fn () => ['current']);
    $redis = Redis::connection('catalogs');
    $suffix = ':'.hash('sha256', 'test');
    $oldKey = 'entry:'.$identity.':'.$old.$suffix;
    $currentKey = 'entry:'.$identity.':'.$current.$suffix;
    expect($redis->exists($oldKey))->toBe(1)->and($redis->exists($currentKey))->toBe(1)
        ->and($redis->ttl($oldKey))->toBeGreaterThan(3500)->and($redis->ttl($currentKey))->toBeGreaterThan(3500);
    $removed = 0;
    for ($i = 0; $i < 100 && $removed === 0; $i++) {
        $removed += $cache->pruneRedisScope($identity, false);
    }
    expect(microtime(true) - $started)->toBeLessThan(3500)
        ->and($removed)->toBe(1)
        ->and($redis->exists($oldKey))->toBe(0)
        ->and($redis->exists($currentKey))->toBe(1);
});

test('Redis cleanup progresses beyond one hundred identities while preserving active entries', function (): void {
    $this->useIsolatedRedis();
    config(['central.reference_cache.deployment' => 'test-'.bin2hex(random_bytes(12)), 'central.reference_cache.backend' => 'redis']);
    $cache = ReferenceCacheGeneration::shared();
    $identities = [];
    for ($i = 0; $i < 101; $i++) {
        $id = hash('sha256', 'scope-'.$i);
        $old = $cache->generation($id);
        $cache->rememberRedis($id, 'item', 3600, fn () => ['old']);
        $token = $cache->begin($id);
        expect($cache->finish($id, $token))->toBeTrue();
        $current = $cache->generation($id);
        $cache->rememberRedis($id, 'item', 3600, fn () => ['active']);
        $identities[] = [$id, $old, $current];
    }

    for ($i = 0; $i < 50; $i++) {
        $cache->prune(false);
    }
    $redis = Redis::connection('catalogs');
    foreach ($identities as [$id, $old, $current]) {
        $suffix = ':'.hash('sha256', 'item');
        expect($redis->exists('entry:'.$id.':'.$old.$suffix))->toBe(0)
            ->and($redis->exists('entry:'.$id.':'.$current.$suffix))->toBe(1);
    }
});

test('Redis cleanup resumes successive scan pages and keeps active entries', function (): void {
    $this->useIsolatedRedis();
    config(['central.reference_cache.deployment' => 'test-'.bin2hex(random_bytes(12))]);
    $cache = ReferenceCacheGeneration::shared();
    $redis = Redis::connection('catalogs');
    $id = hash('sha256', 'many-entries');
    $ttl = 3600;
    $started = hrtime(true);
    $old = $cache->generation($id);
    for ($i = 0; $i < 350; $i++) {
        $cache->rememberRedis($id, 'item-'.$i, $ttl, fn () => ['old']);
    }
    $token = $cache->begin($id);
    expect($cache->finish($id, $token))->toBeTrue();
    $current = $cache->generation($id);
    expect($current)->not->toBe($old);
    $activeKey = 'entry:'.$id.':'.$current.':'.hash('sha256', 'active');
    $cache->rememberRedis($id, 'active', $ttl, fn () => ['active']);
    $this->assertSame('["active"]', $redis->get($activeKey), 'Active entry was not published before pruning.');
    expect($redis->ttl($activeKey))->toBeGreaterThan(3500);
    $removed = 0;
    for ($i = 0; $i < 100; $i++) {
        $removed += $cache->pruneRedisScope($id, false);
        $elapsed = (hrtime(true) - $started) / 1_000_000_000;
        $this->assertSame('["active"]', $redis->get($activeKey), sprintf(
            'Active entry missing or changed after prune pass %d (elapsed %.3f s, TTL %d).',
            $i + 1, $elapsed, $redis->ttl($activeKey),
        ));
    }
    expect((hrtime(true) - $started) / 1_000_000_000)->toBeLessThan(3500)
        ->and($removed)->toBe(350)
        ->and($cache->generation($id))->toBe($current)
        ->and($redis->ttl($activeKey))->toBeGreaterThan(0);
    for ($i = 0; $i < 350; $i++) {
        $oldKey = 'entry:'.$id.':'.$old.':'.hash('sha256', 'item-'.$i);
        expect($redis->exists($oldKey))->toBe(0);
    }
    $this->assertSame('["active"]', $redis->get($activeKey), 'Active entry missing before final cache read.');
    expect($cache->rememberRedis($id, 'active', $ttl, fn () => ['unexpected']))->toBe(['active']);
});

test('Redis expiration rebuilds an entry without rotating the generation', function (): void {
    $this->useIsolatedRedis();
    config(['central.reference_cache.deployment' => 'test-'.bin2hex(random_bytes(12))]);
    $cache = ReferenceCacheGeneration::shared();
    $redis = Redis::connection('catalogs');
    $id = hash('sha256', 'explicit-expiration');
    $generation = $cache->generation($id);
    $key = 'entry:'.$id.':'.$generation.':'.hash('sha256', 'item');
    expect($cache->rememberRedis($id, 'item', 3600, fn () => ['old']))->toBe(['old'])
        ->and($redis->get($key))->toBe('["old"]')
        ->and($redis->ttl($key))->toBeGreaterThan(3500);
    $redis->expire($key, 0);
    expect($redis->exists($key))->toBe(0);
    expect($cache->rememberRedis($id, 'item', 3600, fn () => ['fresh']))->toBe(['fresh'])
        ->and($redis->get($key))->toBe('["fresh"]')
        ->and($cache->generation($id))->toBe($generation);
});

test('Horizon is restricted to a verified central root even in local mode', function (): void {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    $this->seed(AuthorizationSeeder::class);
    $this->app->instance('env', 'local');
    config(['queue.default' => 'redis']);
    $request = Request::create(route('horizon.index'));
    $user = User::factory()->create(['status' => StatusEnum::ACTIVE]);
    $request->setUserResolver(fn () => $user);
    expect(Horizon::check($request))->toBeFalse();
    $user->assignRole(Role::findByName('root', 'central'));
    expect(Horizon::check($request))->toBeTrue();
});

test('Redis rate limiting keeps its counters in a separate store', function (): void {
    $this->useIsolatedRedis();
    $cache = Cache::store('redis');
    $limiter = new RateLimiter(Cache::store('redis-limiter'));
    $key = 'verification-test';

    $cache->put($key, 'application value', 60);
    $limiter->hit($key, 60);
    expect($limiter->tooManyAttempts($key, 1))->toBeTrue()
        ->and($cache->get($key))->toBe('application value');
});

test('a permission object restored from an old cache cannot replace the current database identity', function (): void {
    $this->useIsolatedRedis();
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    $this->seed(AuthorizationSeeder::class);
    config(['permission.cache.store' => 'redis-permissions']);
    $permission = Permission::where('name', 'saas.permissions.view')->firstOrFail();
    $stale = clone $permission;
    $stale->name = 'permission-before-restore';

    $actor = User::factory()->create();
    expect(fn () => $actor->filterPermission($stale, 'central'))
        ->toThrow(PermissionDoesNotExist::class);
});

test('restored Redis permissions cannot restore a revoked central grant', function (): void {
    $this->useIsolatedRedis();
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    $this->seed(AuthorizationSeeder::class);
    config(['permission.cache.store' => 'redis-permissions']);
    $registrar = app(PermissionRegistrar::class);
    $registrar->initializeCache();
    $actor = User::factory()->create(['status' => StatusEnum::ACTIVE]);
    $role = Role::createWithPermissions('redis-'.bin2hex(random_bytes(5)), ['saas.permissions.view' => 7]);
    $actor->assignRole($role);
    expect($actor->checkPermissionTo('saas.permissions.view', 'central'))->toBeTrue();
    $cache = $registrar->getCacheRepository();
    $saved = $cache->get($registrar->cacheKey);
    $permission = Permission::where('name', 'saas.permissions.view')->firstOrFail();
    DB::table('model_has_permissions')->where('model_type', $actor->getMorphClass())
        ->where('model_id', $actor->getKey())->where('permission_id', $permission->getKey())->delete();
    $cache->put($registrar->cacheKey, $saved, now()->addDay());
    expect($actor->fresh()->checkPermissionTo('saas.permissions.view', 'central'))->toBeFalse();
});
