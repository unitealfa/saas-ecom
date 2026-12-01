<?php

use App\Enums\Central\Geography\GeoZoneTypeEnum;
use App\Models\Central\Countries\Country;
use App\Models\Central\Geography\GeographicArea;
use App\Models\Central\Shipping\CarrierGeoMapping;
use App\Models\Central\Shipping\PickupPoint;
use App\Models\Central\Shipping\ShippingCarrier;
use App\Services\Central\Countries\CountryCatalog;
use App\Services\Central\Geography\GeographyCatalog;
use App\Services\Central\Plans\PublicPlanCatalog;
use App\Services\Central\Shipping\CarrierGeoMappingCatalog;
use App\Services\Central\Shipping\PickupPointCatalog;
use App\Services\Central\Shipping\ShippingCarrierCatalog;
use App\Services\ReferenceCacheGeneration;
use Database\Seeders\Central\CountrySeeder;
use Tests\TestCase;

pest()->extend(TestCase::class);

beforeEach(function (): void {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    $this->seed(CountrySeeder::class);
    config(['central.reference_cache.direct_reads' => true]);
});

test('six central catalogues respect the chosen cache mode', function (string $mode): void {
    if ($mode === 'redis') {
        $this->useIsolatedRedis();
    }
    $direct = $mode === 'mysql';
    config([
        'central.reference_cache.deployment' => 'test-'.bin2hex(random_bytes(12)),
        'central.reference_cache.validated' => true,
        'central.reference_cache.direct_reads' => $direct,
        'central.reference_cache.backend' => $mode === 'redis' ? 'redis' : 'file',
    ]);
    $carrier = ShippingCarrier::factory()->create();
    $area = new GeographicArea;
    $area->forceFill(['country_id' => Country::where('code', 'DZ')->sole()->id, 'type' => GeoZoneTypeEnum::PROVINCE,
        'code' => '16', 'name_fr' => 'Alger', 'is_active' => true, 'reference_source' => 'test', 'reference_version' => 'test-1'])->save();
    $mapping = new CarrierGeoMapping;
    $mapping->forceFill(['carrier_id' => $carrier->id, 'geographic_area_id' => $area->id, 'zone_type' => GeoZoneTypeEnum::PROVINCE,
        'external_code' => '16', 'external_name' => 'Alger', 'external_province_code' => '16', 'verification_source' => 'test',
        'mapping_version' => 1, 'is_active' => true])->save();
    $point = PickupPoint::factory()->create(['carrier_id' => $carrier->id, 'province_id' => $area->id]);
    $readers = [
        fn () => app(CountryCatalog::class)->active(),
        fn () => app(GeographyCatalog::class)->find($area->uuid),
        fn () => app(ShippingCarrierCatalog::class)->active(),
        fn () => app(CarrierGeoMappingCatalog::class)->find($mapping->uuid),
        fn () => app(PickupPointCatalog::class)->find($point->uuid),
        fn () => app(PublicPlanCatalog::class)->available(),
    ];
    $db = $carrier->getConnection();
    if (! $direct) {
        expect(ReferenceCacheGeneration::CENTRAL_TTL)->toBe(2592000);
    }
    $db->enableQueryLog();
    try {
        foreach ($readers as $read) {
            $expected = $read();
            $db->flushQueryLog();
            expect($read() == $expected)->toBeTrue();
            expect($db->getQueryLog() === [])->toBe(! $direct);
        }
    } finally {
        $db->disableQueryLog();
        $db->flushQueryLog();
    }
})->with(['mysql', 'file', 'redis']);

test('an unconfigured reference cache reads current SQL on every call', function (): void {
    config([
        'central.reference_cache.deployment' => null,
        'central.reference_cache.validated' => true,
        'central.reference_cache.direct_reads' => false,
    ]);
    $catalog = app(CountryCatalog::class);
    $country = Country::where('code', 'DZ')->sole();
    $catalog->active();
    $country->getConnection()->table('countries')->where('id', $country->id)->update(['name_fr' => 'Valeur SQL actuelle']);

    expect($catalog->active()->find($country->id)->name_fr)->toBe('Valeur SQL actuelle');
});

test('reference cache recovery requires offline confirmation and inactive caching', function (): void {
    config([
        'central.reference_cache.deployment' => 'test-'.bin2hex(random_bytes(12)),
        'central.reference_cache.validated' => true,
    ]);
    $identity = str_repeat('a', 64);
    $this->artisan('aydra:recover-reference-cache', ['identity' => $identity, '--offline' => true])->assertFailed();
    config(['central.reference_cache.validated' => false]);
    $this->artisan('aydra:recover-reference-cache', ['identity' => $identity])->assertFailed();
});

test('direct country reads observe committed changes and rollback', function (): void {
    $country = Country::where('code', 'DZ')->sole();
    $catalog = app(CountryCatalog::class);
    $original = $catalog->active()->find($country->id)->name_fr;
    $db = $country->getConnection();
    $db->beginTransaction();
    try {
        $country->forceFill(['name_fr' => 'Temporary'])->save();
        expect($catalog->active()->find($country->id)->name_fr)->toBe('Temporary');
    } finally {
        $db->rollBack();
    }
    expect($catalog->active()->find($country->id)->name_fr)->toBe($original);
});

test('country cache stays central when tenant storage path changes', function (): void {
    config([
        'central.reference_cache.deployment' => 'test-'.bin2hex(random_bytes(12)),
        'central.reference_cache.validated' => true,
        'central.reference_cache.direct_reads' => false,
    ]);
    $catalog = app(CountryCatalog::class);
    $catalog->invalidate();
    $expected = $catalog->active()->modelKeys();
    $original = app()->storagePath();
    $db = (new Country)->getConnection();
    $db->enableQueryLog();
    $db->flushQueryLog();
    try {
        app()->useStoragePath($original.'/simulated-tenant');
        expect(app(CountryCatalog::class)->active()->modelKeys())->toBe($expected);
        expect($db->getQueryLog())->toBe([]);
    } finally {
        app()->useStoragePath($original);
        $db->disableQueryLog();
        $db->flushQueryLog();
    }
});

test('direct country reads respect nested commits and an outer rollback', function (): void {
    $country = Country::where('code', 'DZ')->sole();
    $catalog = app(CountryCatalog::class);
    $original = $catalog->active()->find($country->id)->name_fr;
    $db = $country->getConnection();
    $db->beginTransaction();
    try {
        $db->beginTransaction();
        $db->table('countries')->where('id', $country->id)->update(['name_fr' => 'Nested change']);
        $db->commit();
        expect($catalog->active()->find($country->id)->name_fr)->toBe('Nested change');
    } finally {
        $db->rollBack();
    }
    expect($catalog->active()->find($country->id)->name_fr)->toBe($original);
});

test('grouped SQL writes protect dependent generations through the outer transaction', function (): void {
    config([
        'central.reference_cache.deployment' => 'test-'.bin2hex(random_bytes(12)),
        'central.reference_cache.validated' => true,
        'central.reference_cache.direct_reads' => false,
    ]);
    $country = Country::where('code', 'DZ')->sole();
    $db = $country->getConnection();
    $cache = ReferenceCacheGeneration::shared();
    $id = ReferenceCacheGeneration::scope($db, 'countries');
    $geo = ReferenceCacheGeneration::scope($db, 'geography');
    $plans = ReferenceCacheGeneration::scope($db, 'plans');
    $catalog = app(CountryCatalog::class);
    $original = $catalog->active()->find($country->id)->name_fr;
    $generation = $cache->generation($id);
    $planGeneration = $cache->generation($plans);
    $db->beginTransaction();
    try {
        $db->transaction(fn () => $db->table('countries')->where('id', $country->id)->update(['name_fr' => 'Nested change']));
        expect($cache->generation($id))->toBeNull()
            ->and($cache->generation($geo))->toBeNull()
            ->and($cache->generation($plans))->toBe($planGeneration)
            ->and($catalog->active()->find($country->id)->name_fr)->toBe('Nested change');
    } finally {
        $db->rollBack();
    }

    expect($cache->generation($id))->not->toBeNull()->not->toBe($generation)
        ->and($catalog->active()->find($country->id)->name_fr)->toBe($original);
    $db->transaction(fn () => $db->table('countries')->where('id', $country->id)->update(['name_fr' => 'Committed change']));
    expect($catalog->active()->find($country->id)->name_fr)->toBe('Committed change');
});
