<?php

use App\Models\Central\Features\Feature;
use App\Models\Central\Plans\Plan;
use App\Models\Central\Plans\PlanFeature;
use App\Models\Central\Shipping\ShippingCarrier;
use App\Models\Central\Subscriptions\Subscription;
use App\Models\Central\Tenants\Tenant;
use App\Models\Tenant\Shipping\ShippingProvider;
use App\Models\Tenant\Users\User as TenantUser;
use App\Models\User;
use App\Services\Tenant\Authorization\TenantQuotaService;
use App\Services\Tenant\Shipping\CustomerShippingRates;
use Database\Seeders\Central\TenantShippingQuotaFeatureSeeder;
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

test('plan quotas independently limit selected carriers and private couriers per shop', function (): void {
    $this->seed(TenantShippingQuotaFeatureSeeder::class);
    $owner = User::factory()->create();
    $plan = Plan::factory()->create();
    foreach ([Feature::SHIPPING_CARRIERS_CODE, Feature::SHIPPING_PRIVATE_COURIERS_CODE] as $code) {
        PlanFeature::factory()->create([
            'plan_id' => $plan->id, 'feature_id' => Feature::where('code', $code)->sole()->id,
            'is_active' => true, 'limit' => 1,
        ]);
    }
    Subscription::factory()->create([
        'user_id' => $owner->id, 'plan_id' => $plan->id,
        'period_starts_at' => now()->subDay(), 'period_ends_at' => now()->addMonth(),
    ]);
    $tenant = Tenant::factory()->create(['user_id' => $owner->id]);
    $carriers = ShippingCarrier::factory()->count(2)->create(['is_active' => true]);

    $tenant->run(function () use ($carriers): void {
        $actor = TenantUser::factory()->create();
        $actor->forceFill(['status' => 1, 'membership_status' => 1, 'joined_at' => now(), 'email_verified_at' => now()])->save();
        $actor->givePermissionTo('shop.delivery.rates.update');
        expect(fn () => app(CustomerShippingRates::class)->saveCarrierSelection(
            $actor, $carriers->pluck('uuid')->all(),
        ))->toThrow(ValidationException::class, 'Limite de l’offre atteinte : 1 transporteur(s) maximum.');
        expect(DB::connection('tenant')->table('shop_carriers')->where('is_active', true)->count())->toBe(0);

        $courierUser = TenantUser::factory()->create();
        ShippingProvider::create([
            'user_id' => $courierUser->id, 'type' => 2, 'name' => 'Livreur existant', 'is_active' => true,
        ]);
        expect(fn () => app(TenantQuotaService::class)->assertCanAddPrivateCourier())
            ->toThrow(ValidationException::class, 'Limite de l’offre atteinte : 1 livreur(s) privé(s) maximum.');
    });
});
