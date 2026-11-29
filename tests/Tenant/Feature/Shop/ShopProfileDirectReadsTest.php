<?php

use App\Models\Central\Tenants\Tenant;
use App\Models\Tenant\Shop\Shop;
use App\Services\ReferenceCacheGeneration;
use App\Services\Tenant\Shop\ShopProfileCatalog;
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

test('shop reads reflect grouped updates and remain isolated between tenants', function (bool $direct): void {
    config([
        'central.reference_cache.deployment' => 'test-'.bin2hex(random_bytes(12)),
        'central.reference_cache.validated' => true,
        'central.reference_cache.direct_reads' => $direct,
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
})->with([true, false]);
