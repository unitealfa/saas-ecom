<?php

use App\Enums\Central\Tenants\StatusEnum as TenantStatus;
use App\Enums\VerificationStatusEnum;
use App\Models\Central\Tenants\Tenant;
use App\Models\Central\Features\Feature;
use App\Models\Central\Plans\Plan;
use App\Models\Central\Plans\PlanFeature;
use App\Models\Tenant\Users\User as LocalUser;
use App\Models\User;
use App\Services\Central\Subscriptions\DefaultSubscription;
use Database\Factories\Central\DomainFactory;
use Database\Seeders\Central\FreePlanSeeder;
use Tests\TestCase;

afterEach(function (): void {
    tenancy()->end();
    foreach (Tenant::withTrashed()->get() as $tenant) {
        TestCase::dropIsolatedMysqlDatabase($tenant->database()->getName());
    }
});

test('the owner can save and publish sales terms separately', function (): void {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    $this->seed(FreePlanSeeder::class);
    $plan = Plan::factory()->create(['name' => 'Sales terms test', 'is_active' => true,
        'monthly_price' => '0.00', 'annual_price' => '0.00']);
    PlanFeature::factory()->create(['plan_id' => $plan->id,
        'feature_id' => Feature::where('code', Feature::SHOPS_CODE)->sole()->id, 'limit' => 2, 'is_active' => true]);
    Plan::where('is_default', true)->update(['is_default' => null]);
    $plan->forceFill(['is_default' => true])->save();
    $admin = User::factory()->create();
    $owner = User::factory()->create(['legal_verified_by_id' => $admin->id,
        'legal_verification_status' => VerificationStatusEnum::VERIFIED, 'legal_verified_at' => now(), 'legal_profile_version' => 1]);
    app(DefaultSubscription::class)->ensure($owner);
    $tenant = Tenant::factory()->create(['user_id' => $owner->id]);
    $tenant->forceFill(['status' => TenantStatus::ACTIVE])->save();
    $domain = DomainFactory::new()->create(['tenant_id' => $tenant->id, 'domain' => $tenant->slug.'.aydra.localhost',
        'is_primary' => true, 'verification_status' => VerificationStatusEnum::VERIFIED, 'verified_at' => now()]);
    config(['session.driver' => 'database']);
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    $base = rtrim($domain->publicUrl(), '/');
    $this->get($base.'/admin/content-pages/sales-terms')->assertRedirect($base.'/login');
    $start = $this->actingAs($owner, 'central')->get(route('owner.shops.access', $tenant))->assertRedirect()->headers->get('Location');
    $handoff = $this->get($start)->assertRedirect();
    $cookieName = 'aydra_tenant_'.$tenant->id;
    $this->withUnencryptedCookie($cookieName, $handoff->getCookie($cookieName, decrypt: false)->getValue());
    $grant = $this->actingAs($owner, 'central')->get($handoff->headers->get('Location'))->assertRedirect();
    $accepted = $this->get($grant->headers->get('Location'))->assertRedirect($base.'/admin');
    $this->withUnencryptedCookie($cookieName, $accepted->getCookie($cookieName, decrypt: false)->getValue());

    $url = $base.'/admin/content-pages/sales-terms';
    $this->get($url)->assertOk()->assertSee('Aucune version publique active');
    $this->put($url, ['text' => 'Premières conditions.'])->assertRedirect($url);
    $this->get($base.'/conditions-de-vente')->assertNotFound();
    $this->patch($url.'/publication', ['expected_version' => 1, 'action' => 'publish'])->assertRedirect($url);
    $this->get($base.'/conditions-de-vente')->assertOk()->assertSee('Premières conditions.');
    $this->put($url, ['expected_version' => 2, 'text' => 'Conditions modifiées.'])->assertRedirect($url);
    $this->get($url)->assertOk()->assertSee('Publier la version enregistrée')->assertSee('Dépublier');
    $this->get($base.'/conditions-de-vente')->assertOk()->assertSee('Premières conditions.')->assertDontSee('Conditions modifiées.');
    $tenant->run(function () use ($owner): void {
        LocalUser::where('central_user_uuid', $owner->uuid)->sole()->revokePermissionTo('shop.storefront.publish');
    });
    $this->patch($url.'/publication', ['expected_version' => 3, 'action' => 'publish'])->assertForbidden();
    $tenant->run(function () use ($owner): void {
        LocalUser::where('central_user_uuid', $owner->uuid)->sole()->givePermissionTo('shop.storefront.publish');
    });
    $this->patch($url.'/publication', ['expected_version' => 3, 'action' => 'publish'])->assertRedirect($url);
    $this->get($base.'/conditions-de-vente')->assertOk()->assertSee('Conditions modifiées.');
});
