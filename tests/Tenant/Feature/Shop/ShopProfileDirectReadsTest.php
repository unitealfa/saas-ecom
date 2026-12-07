<?php

use App\Models\Central\Tenants\Tenant;
use App\Models\Tenant\Shop\Shop;
use App\Services\ReferenceCacheGeneration;
use App\Services\Tenant\Shop\ShopProfileCatalog;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

beforeEach(function (): void {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    config(['central.reference_cache.direct_reads' => true]);
});

afterEach(function (): void {
    tenancy()->end();
    foreach (Tenant::withTrashed()->get() as $tenant) {
        TestCase::dropIsolatedMysqlDatabase($tenant->database()->getName());
    }
});

test('shop reads reflect grouped updates and remain isolated between tenants', function (string $mode): void {
    if ($mode === 'redis') {
        $this->useIsolatedRedis();
    }
    config([
        'central.reference_cache.deployment' => 'test-'.bin2hex(random_bytes(12)),
        'central.reference_cache.validated' => true,
        'central.reference_cache.direct_reads' => $mode === 'mysql',
        'central.reference_cache.backend' => $mode === 'redis' ? 'redis' : 'file',
    ]);
    expect(ReferenceCacheGeneration::SHOP_TTL)->toBe(86400);
    $first = Tenant::factory()->create();
    $second = Tenant::factory()->create();
    $first->run(function (): void {
        $catalog = app(ShopProfileCatalog::class);
        $catalog->publicProfile();
        Shop::query()->update(['description' => 'Tenant direct read']);
        expect($catalog->publicProfile()['description'])->toBe('Tenant direct read');
    });
    $second->run(function (): void {
        expect(app(ShopProfileCatalog::class)->publicProfile()['description'])->not->toBe('Tenant direct read');
    });
})->with(['mysql', 'file', 'redis']);

test('MySQL sessions and Redis Spatie caches stay isolated across consecutive tenant contexts', function (): void {
    $this->useIsolatedRedis();
    $first = Tenant::factory()->create();
    $second = Tenant::factory()->create();
    config([
        'session.driver' => 'database', 'session.connection' => 'mysql', 'session.store' => null,
        'permission.cache.store' => 'redis-permissions',
    ]);
    app('session')->forgetDrivers();
    $registrar = app(PermissionRegistrar::class);
    $registrar->initializeCache();
    $write = function (string $label) use ($registrar): void {
        $handler = app('session')->driver()->getHandler();
        expect($handler->read(str_repeat('a', 40)))->toBe('');
        $handler->write(str_repeat('a', 40), $label);
        expect($registrar->getCacheRepository()->get($registrar->cacheKey))->toBeNull();
        $registrar->getCacheRepository()->put($registrar->cacheKey, $label);
    };

    $write('central');
    $first->run(fn () => $write('first'));
    $second->run(fn () => $write('second'));
    $first->run(function () use ($registrar): void {
        expect(app('session')->driver()->getHandler()->read(str_repeat('a', 40)))->toBe('first')
            ->and($registrar->getCacheRepository()->get($registrar->cacheKey))->toBe('first');
    });
    expect(app('session')->driver()->getHandler()->read(str_repeat('a', 40)))->toBe('central')
        ->and($registrar->getCacheRepository()->get($registrar->cacheKey))->toBe('central');
});
