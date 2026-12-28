<?php

use App\Models\Central\Tenants\Tenant;
use App\Models\User;
use App\Services\Tenant\Shipping\CustomerShippingRates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

require_once __DIR__.'/../../../Support/ShopProfileFixtures.php';

beforeEach(function (): void {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
});

afterEach(function (): void {
    tenancy()->end();
    foreach (Tenant::withTrashed()->get() as $tenant) {
        TestCase::dropIsolatedMysqlDatabase($tenant->database()->getName());
    }
});

test('home delivery uses the commune price first and never turns missing rates into free delivery', function (): void {
    $geo = shopProfileGeography();
    $tenant = Tenant::factory()->create(['user_id' => User::factory()->create()->id]);
    $tenant->run(function () use ($geo): void {
        $rates = app(CustomerShippingRates::class);
        $db = DB::connection('tenant');
        expect($rates->find($geo['province_uuid'], $geo['municipality_uuid']))->toBeNull();
        $base = ['record_type' => 1, 'delivery_mode' => 1, 'service_type' => 1,
            'province_uuid' => $geo['province_uuid'], 'is_active' => true, 'created_at' => now(), 'updated_at' => now()];
        $db->table('shipping_rates')->insert([...$base, 'uuid' => (string) Str::uuid(), 'amount' => '500.00']);
        expect($rates->find($geo['province_uuid'], $geo['municipality_uuid']))->toBe('500.00');
        $specific = (string) Str::uuid();
        $db->table('shipping_rates')->insert([...$base, 'uuid' => $specific,
            'municipality_uuid' => $geo['municipality_uuid'], 'amount' => '0.00']);
        expect($rates->find($geo['province_uuid'], $geo['municipality_uuid']))->toBe('0.00');
        $db->table('shipping_rates')->where('uuid', $specific)->update(['is_active' => false]);
        expect($rates->find($geo['province_uuid'], $geo['municipality_uuid']))->toBe('500.00')
            ->and($rates->find($geo['province_uuid'], (string) Str::uuid()))->toBeNull();
    });
});

test('shop delivery checkout uses only a configured customer delivery rate', function (): void {
    $geo = shopProfileGeography();
    $tenant = Tenant::factory()->create(['user_id' => User::factory()->create()->id]);
    $tenant->run(function () use ($geo): void {
        $db = DB::connection('tenant');
        $db->table('shipping_rates')->insert([
            'uuid' => (string) Str::uuid(), 'record_type' => 1, 'delivery_mode' => 1, 'service_type' => 1,
            'province_uuid' => $geo['province_uuid'], 'municipality_uuid' => null, 'amount' => '640.00',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $rates = app(CustomerShippingRates::class);
        $snapshot = $rates->checkoutSelection('shop', null, $geo['province_uuid'], $geo['municipality_uuid'], 1);

        expect($rates->shopDeliveryAvailable($geo['province_uuid']))->toBeTrue()
            ->and($snapshot['type'])->toBe('shop_delivery')
            ->and($snapshot['rate']['service'])->toBe('delivery')
            ->and($snapshot['rate']['amount'])->toBe('640.00')
            ->and($snapshot['rate']['scope'])->toBe('province');

        expect(fn () => $rates->checkoutSelection('shop', null, $geo['province_uuid'], $geo['municipality_uuid'], 2))
            ->toThrow(ValidationException::class);

        $db->table('shipping_rates')->update(['is_active' => false]);
        expect($rates->shopDeliveryAvailable($geo['province_uuid']))->toBeFalse()
            ->and(fn () => $rates->checkoutSelection('shop', null, $geo['province_uuid'], $geo['municipality_uuid'], 1))
            ->toThrow(ValidationException::class);
    });
});
