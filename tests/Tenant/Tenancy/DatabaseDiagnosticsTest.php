<?php

use App\Enums\Central\Tenants\StatusEnum as TenantStatus;
use App\Enums\Central\Users\StatusEnum as OwnerStatus;
use App\Enums\Tenant\Users\MembershipStatusEnum;
use App\Enums\VerificationStatusEnum;
use App\Models\Central\Subscriptions\Subscription;
use App\Models\Tenant;
use App\Models\Tenant\Users\User as ShopUser;
use App\Models\User;
use App\Services\Central\Tenants\TenantProvisioner;
use Database\Factories\Central\DomainFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Stancl\Tenancy\Events\TenantCreated;
use Tests\TestCase;

beforeEach(function (): void {
    isolateLocalFixtureStorage();
    config(['app.debug' => true, 'tenancy.database.suffix' => '', 'tenancy.saas_base_domain' => 'aydra.localhost']);
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
});

afterEach(function (): void {
    tenancy()->end();
    foreach (Tenant::get() as $tenant) {
        $name = $tenant->database()->getName();

        TestCase::dropIsolatedMysqlDatabase($name);
    }
    cleanLocalFixtureStorage();
});

test('local diagnostics show correct domains isolated shop ids and measured query counts', function (): void {
    Storage::fake('local');
    // The current local admin seeder no longer creates demo shops.
    // Build only the data required by this diagnostics integration test.
    Event::fake([TenantCreated::class]);

    foreach ([1, 2] as $number) {
        $owner = User::factory()->create([
            'email' => "boutique{$number}@example.test",
            'password' => 'LocalTest!2026-Owner',
            'status' => OwnerStatus::ACTIVE,
        ]);
        Subscription::factory()->create(['user_id' => $owner->id]);
        $tenant = Tenant::factory()->create([
            'user_id' => $owner->id,
            'slug' => "boutique{$number}",
            'shop_name' => "Boutique {$number}",
            'document_prefix' => "BOUTIQUE{$number}",
        ]);

        // Real isolated schema and profile, no fake tenant database.
        app(TenantProvisioner::class)->provision($tenant);
        $tenant->refresh();
        $tenant->forceFill([
            'status' => TenantStatus::ACTIVE,
            'is_primary' => true,
            'activation_priority' => 1,
        ])->save();

        DomainFactory::new()->create([
            'tenant_id' => $tenant->id,
            'domain' => "boutique{$number}.aydra.localhost",
            'is_primary' => true,
            'verification_status' => VerificationStatusEnum::VERIFIED,
            'verified_at' => now(),
        ]);

        $tenant->run(function () use ($number): void {
            ShopUser::factory()->create([
                'email' => "employee{$number}@example.test",
                'membership_status' => MembershipStatusEnum::ACTIVE,
                'joined_at' => now(),
                'email_verified_at' => now(),
            ]);

            $db = DB::connection('tenant');
            $province = (string) Str::uuid();
            $municipality = (string) Str::uuid();
            $now = now()->format('Y-m-d H:i:s');
            $db->transaction(function () use ($db, $number, $province, $municipality, $now): void {
                foreach (range(1, 50) as $index) {
                    $key = "diagnostics:{$number}:{$index}";
                    $orderId = $db->table('orders')->insertGetId([
                        'uuid' => (string) Str::uuid(),
                        'number' => sprintf('BOUTIQUE%d-LOCAL-%04d', $number, $index),
                        'data_policy_version' => 'v1',
                        'data_notice_acknowledged_at' => $now,
                        'order_type' => 1, 'channel' => 1, 'commercial_status' => 1,
                        'submission_key' => $key,
                        'submission_hash' => hash('sha256', $key),
                        'lock_version' => 0, 'retention_hold' => false,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $revisionId = $db->table('order_revisions')->insertGetId([
                        'uuid' => (string) Str::uuid(), 'order_id' => $orderId,
                        'province_uuid' => $province, 'municipality_uuid' => $municipality,
                        'revision_number' => 1, 'currency' => 'DZD', 'country_code' => 'DZ',
                        'legal_seller_snapshot' => '{}', 'shipping_tax_snapshot' => '{}',
                        'recipient_last_name' => 'Client fictif', 'phone' => '+213555000000',
                        'address' => 'Adresse fictive', 'province_name' => 'Alger',
                        'municipality_name' => 'Alger Centre', 'delivery_mode' => 1,
                        'catalog_subtotal' => 1000, 'applied_subtotal' => 1000,
                        'customer_shipping_fee' => 300, 'shipping_discount' => 0,
                        'shipping_charge_bearer' => 1, 'merchant_shipping_amount' => 300,
                        'order_total' => 1300, 'amount_to_collect' => 1300,
                        'sales_terms_version' => 'v1', 'sales_terms_snapshot' => '{}',
                        'created_at' => $now,
                    ]);
                    $db->table('orders')->where('id', $orderId)->update(['current_revision_id' => $revisionId]);
                }
            });
        });
    }
    $this->get('http://aydra.localhost/_dev/database')->assertOk()
        ->assertSee('boutique1.aydra.localhost')->assertSee('boutique2.aydra.localhost')
        ->assertSee(config('tenancy.database.prefix').'boutique1')->assertSee(config('tenancy.database.prefix').'boutique2')
        ->assertDontSee('LocalTest!2026-Owner')->assertHeader('Cache-Control', 'no-store, private');

    foreach ([1, 2] as $number) {
        $tenant = Tenant::where('slug', 'boutique'.$number)->firstOrFail();
        $tenant->run(function (): void {
            DB::connection('tenant')->table('users')->whereNull('central_user_uuid')->update(['last_name' => '<script>alert(1)</script>']);
        });
        $other = $number === 1 ? 2 : 1;
        $this->get('http://boutique'.$number.'.aydra.localhost/_dev/database')->assertOk()
            ->assertSee('The id of the current tenant is '.$tenant->id)
            ->assertSee(config('tenancy.database.prefix').'boutique'.$number)
            ->assertSee('BOUTIQUE'.$number.'-LOCAL-0050')
            ->assertDontSee('BOUTIQUE'.$other.'-LOCAL-')->assertDontSee('boutique'.$other.'@example.test')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false)
            ->assertViewHas('measures', fn (array $rows): bool => $rows[0]['queries'] === 1 && $rows[0]['rows'] === 20 && $rows[1]['queries'] === 21 && $rows[2]['queries'] === 2);
        expect(tenancy()->initialized)->toBeFalse();
    }

    $this->app['env'] = 'production';
    $this->get('http://boutique1.aydra.localhost/_dev/database')->assertNotFound()->assertDontSee('boutique1@example.test');
});

test('central diagnostics are hidden outside the local debug loopback boundary', function (string $environment, bool $debug, string $ip): void {
    $this->app['env'] = $environment;
    config(['app.debug' => $debug]);
    $this->withServerVariables(['REMOTE_ADDR' => $ip])->get('http://aydra.localhost/_dev/database')
        ->assertNotFound()->assertDontSee('Comptes centraux');
})->with([
    'production' => ['production', true, '127.0.0.1'],
    'debug disabled' => ['local', false, '127.0.0.1'],
    'remote request' => ['local', true, '192.0.2.1'],
]);

test('unknown tenant hosts do not expose database diagnostics', function (): void {
    $this->get('http://unknown.aydra.localhost/_dev/database')->assertNotFound();
});
