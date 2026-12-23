<?php

use App\Enums\Central\Features\PeriodEnum;
use App\Enums\Central\Features\QuotaScopeEnum;
use App\Enums\Central\Features\ValueTypeEnum;
use App\Models\Central\Features\Feature;
use App\Models\Central\Plans\Plan;
use App\Models\Central\Plans\PlanFeature;
use App\Models\Central\Roles\Role;
use App\Models\User;
use Database\Seeders\Central\AuthorizationSeeder;
use Database\Seeders\Central\FreePlanSeeder;
use Database\Seeders\Central\LandingPageQuotaFeatureSeeder;
use Database\Seeders\Central\LocalStorefrontDemoSeeder;

test('landing quota registration is additive and available in the existing plan screens', function (): void {
    $this->withoutVite();
    $plan = Plan::factory()->create();
    $before = PlanFeature::count();
    $this->seed(LandingPageQuotaFeatureSeeder::class);
    $this->seed(LandingPageQuotaFeatureSeeder::class);
    $features = Feature::whereIn('code', [Feature::LANDING_PAGES_CODE, Feature::LANDING_PAGE_URLS_CODE, Feature::LANDING_PAGES_PER_PRODUCT_CODE])->get()->keyBy('code');
    expect($features)->toHaveCount(3)->and(PlanFeature::count())->toBe($before);
    foreach ($features as $feature) {
        expect($feature->is_active)->toBeTrue()
            ->and($feature->isSystem())->toBeTrue()
            ->and($feature->value_type)->toBe(ValueTypeEnum::QUANTITY)
            ->and($feature->quota_scope)->toBe(QuotaScopeEnum::TENANT)
            ->and($feature->period)->toBe(PeriodEnum::LIFETIME);
    }
    $this->seed(AuthorizationSeeder::class);
    $actor = User::factory()->create();
    $actor->assignRole(Role::createWithPermissions('landing-plan-test', [
        'saas.plans.view' => 7, 'saas.plans.create' => 7,
        'saas.plans.versions.create' => 7, 'saas.plans.features.update' => 7,
    ]));
    $this->actingAs($actor, 'central')->get(route('central.plan-pages.create'))->assertOk()
        ->assertSee($features[Feature::LANDING_PAGES_CODE]->name)
        ->assertSee($features[Feature::LANDING_PAGE_URLS_CODE]->name)
        ->assertSee($features[Feature::LANDING_PAGES_PER_PRODUCT_CODE]->name);
    $this->get(route('central.plan-pages.show', $plan))->assertOk()
        ->assertSee($features[Feature::LANDING_PAGES_CODE]->name)
        ->assertSee($features[Feature::LANDING_PAGE_URLS_CODE]->name)
        ->assertSee($features[Feature::LANDING_PAGES_PER_PRODUCT_CODE]->name);
    $pages = $features[Feature::LANDING_PAGES_CODE]->uuid;
    $urls = $features[Feature::LANDING_PAGE_URLS_CODE]->uuid;
    $perProduct = $features[Feature::LANDING_PAGES_PER_PRODUCT_CODE]->uuid;
    $this->post(route('central.plan-pages.versions.store', $plan), [
        'expected_state' => $plan->compositionState($plan->features), 'expected_latest_version' => $plan->version,
        'draft' => ['preview' => '1', 'edit_features' => '1', 'selected' => [$pages, $urls, $perProduct],
            'enabled' => [$pages => '1', $urls => '1', $perProduct => '1'], 'limits' => [$pages => '10', $urls => '5', $perProduct => '']],
    ])->assertSessionHasNoErrors()->assertRedirect();
    $version = Plan::where('code', $plan->code)->where('version', 2)->sole();
    expect($version->features()->where('feature_id', $features[Feature::LANDING_PAGES_CODE]->id)->sole()->limit)->toBe(10)
        ->and($version->features()->where('feature_id', $features[Feature::LANDING_PAGE_URLS_CODE]->id)->sole()->limit)->toBe(5)
        ->and($version->features()->where('feature_id', $features[Feature::LANDING_PAGES_PER_PRODUCT_CODE]->id)->sole()->limit)->toBeNull()
        ->and($plan->features()->count())->toBe(0);
});

test('landing quota seeder refuses an incompatible existing feature atomically', function (): void {
    Feature::factory()->create(['code' => Feature::LANDING_PAGE_URLS_CODE, 'quota_scope' => QuotaScopeEnum::OWNER]);
    expect(fn () => $this->seed(LandingPageQuotaFeatureSeeder::class))->toThrow(LogicException::class);
    expect(Feature::where('code', Feature::LANDING_PAGES_CODE)->exists())->toBeFalse()
        ->and(Feature::where('code', Feature::LANDING_PAGE_URLS_CODE)->sole()->quota_scope)->toBe(QuotaScopeEnum::OWNER);
});

test('free plan generation never grants landing capacity without an explicit choice', function (): void {
    $this->seed(FreePlanSeeder::class);
    $previous = Plan::where('is_default', true)->sole();
    $this->seed(LandingPageQuotaFeatureSeeder::class);
    $this->seed(FreePlanSeeder::class);
    $default = Plan::where('is_default', true)->sole();
    $ids = Feature::whereIn('code', [Feature::LANDING_PAGES_CODE, Feature::LANDING_PAGE_URLS_CODE, Feature::LANDING_PAGES_PER_PRODUCT_CODE])->pluck('id');
    expect($default->id)->toBe($previous->id)
        ->and(PlanFeature::whereIn('feature_id', $ids)->count())->toBe(0);
    (new ReflectionMethod(LocalStorefrontDemoSeeder::class, 'assertDefaultPlanReady'))
        ->invoke(new LocalStorefrontDemoSeeder);
});

test('free plan regeneration preserves explicitly configured landing quotas', function (): void {
    $this->seed(LandingPageQuotaFeatureSeeder::class);
    $this->seed(FreePlanSeeder::class);
    $old = Plan::where('is_default', true)->sole();
    $manual = Plan::create(['code' => 'free', 'version' => $old->version + 1, 'name' => 'Gratuit complet',
        'monthly_price' => '0.00', 'annual_price' => '0.00', 'is_active' => false]);
    foreach ($old->features as $grant) {
        PlanFeature::create(['plan_id' => $manual->id, 'feature_id' => $grant->feature_id,
            'is_active' => $grant->is_active, 'limit' => $grant->limit]);
    }
    $page = Feature::where('code', Feature::LANDING_PAGES_CODE)->sole();
    $url = Feature::where('code', Feature::LANDING_PAGE_URLS_CODE)->sole();
    PlanFeature::create(['plan_id' => $manual->id, 'feature_id' => $page->id, 'is_active' => true, 'limit' => 3]);
    PlanFeature::create(['plan_id' => $manual->id, 'feature_id' => $url->id, 'is_active' => false, 'limit' => 0]);
    $perProduct = Feature::where('code', Feature::LANDING_PAGES_PER_PRODUCT_CODE)->sole();
    PlanFeature::create(['plan_id' => $manual->id, 'feature_id' => $perProduct->id, 'is_active' => true, 'limit' => 2]);
    $old->forceFill(['is_default' => null])->save();
    $old->forceFill(['is_active' => false])->save();
    $manual->forceFill(['is_active' => true, 'is_default' => true])->save();
    $this->seed(FreePlanSeeder::class);
    expect(Plan::where('is_default', true)->sole()->id)->toBe($manual->id);
    Feature::factory()->create(['is_active' => true]);
    $this->seed(FreePlanSeeder::class);
    $default = Plan::where('is_default', true)->sole();
    expect($default->id)->not->toBe($manual->id)
        ->and($default->features()->where('feature_id', $page->id)->sole()->limit)->toBe(3)
        ->and($default->features()->where('feature_id', $url->id)->sole()->is_active)->toBeFalse()
        ->and($default->features()->where('feature_id', $url->id)->sole()->limit)->toBe(0)
        ->and($default->features()->where('feature_id', $perProduct->id)->sole()->limit)->toBe(2);
    (new ReflectionMethod(LocalStorefrontDemoSeeder::class, 'assertDefaultPlanReady'))
        ->invoke(new LocalStorefrontDemoSeeder);
});

test('demo preflight still refuses a missing non-landing free-plan entitlement', function (): void {
    $this->seed(FreePlanSeeder::class);
    $this->seed(LandingPageQuotaFeatureSeeder::class);
    Feature::factory()->create(['is_active' => true]);
    $check = new ReflectionMethod(LocalStorefrontDemoSeeder::class, 'assertDefaultPlanReady');
    expect(fn () => $check->invoke(new LocalStorefrontDemoSeeder))->toThrow(LogicException::class,
        'Le plan Gratuit complet doit être préparé avant la démonstration.');
});
