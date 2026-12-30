<?php

use App\Models\Central\Features\Feature;
use App\Models\Central\Plans\Plan;
use App\Models\Central\Plans\PlanFeature;
use App\Models\Central\Roles\Role;
use App\Models\Central\Subscriptions\Subscription;
use App\Models\User;
use App\Services\Central\Plans\FreePlanCatalog;
use App\Services\Central\Plans\FreePlanTeamQuotaService;
use Database\Seeders\Central\AuthorizationSeeder;
use Database\Seeders\Central\FreePlanSeeder;
use Database\Seeders\Central\TenantShippingQuotaFeatureSeeder;
use Database\Seeders\Central\TenantTeamQuotaFeatureSeeder;

test('complete free plan replaces the commercial offer without changing historical subscriptions', function (): void {
    $this->seed(TenantTeamQuotaFeatureSeeder::class);
    $this->seed(TenantShippingQuotaFeatureSeeder::class);
    $old = Plan::factory()->create(['code' => 'free', 'name' => 'Gratuit', 'is_default' => true]);
    $paid = Plan::factory()->create(['monthly_price' => '100.00', 'annual_price' => '1000.00']);
    Feature::factory()->create(['is_active' => true]);
    Feature::factory()->create(['is_active' => false]);
    $freeSubscription = Subscription::factory()->create(['plan_id' => $old->id]);
    $paidSubscription = Subscription::factory()->create(['plan_id' => $paid->id]);
    $freeBefore = $freeSubscription->fresh()->getRawOriginal();
    $paidBefore = $paidSubscription->fresh()->getRawOriginal();

    $this->seed(FreePlanSeeder::class);

    $current = app(FreePlanCatalog::class)->current();
    $activeFeatures = Feature::query()->where('is_active', true)->pluck('id')->sort()->values()->all();
    $grants = $current->features()->get();
    $shopFeatureId = Feature::where('code', Feature::SHOPS_CODE)->sole()->id;
    expect($current->id)->not->toBe($old->id)
        ->and($current->name)->toBe('Gratuit complet')
        ->and($current->monthly_price)->toBe('0.00')
        ->and($current->annual_price)->toBe('0.00')
        ->and($current->is_active)->toBeTrue()
        ->and($current->is_default)->toBeTrue()
        ->and($old->fresh()->is_active)->toBeFalse()
        ->and($old->fresh()->is_default)->toBeNull()
        ->and($grants->pluck('feature_id')->sort()->values()->all())->toBe($activeFeatures)
        ->and($grants->every(fn (PlanFeature $grant): bool => $grant->is_active && $grant->limit === ($grant->feature_id === $shopFeatureId ? 2 : null)))->toBeTrue()
        ->and($freeSubscription->fresh()->getRawOriginal())->toBe($freeBefore)
        ->and($paidSubscription->fresh()->getRawOriginal())->toBe($paidBefore);

    $plans = Plan::query()->count();
    $grantCount = PlanFeature::query()->count();
    $this->seed(FreePlanSeeder::class);
    expect(Plan::query()->count())->toBe($plans)
        ->and(PlanFeature::query()->count())->toBe($grantCount)
        ->and(app(FreePlanCatalog::class)->current()->id)->toBe($current->id);
});

// Aucune exécution automatique. Ce projet utilise MySQL temporaire isolé pour les tests.

test('free offer team quotas create an active version while preserving historical subscriptions and shop quota', function (): void {
    $this->seed(TenantTeamQuotaFeatureSeeder::class);
    $this->seed(TenantShippingQuotaFeatureSeeder::class);
    $this->seed(FreePlanSeeder::class);
    $this->seed(AuthorizationSeeder::class);
    $actor = User::factory()->create();
    $actor->assignRole(Role::findByName('root', 'central'));

    $current = app(FreePlanCatalog::class)->current();
    $current->forceFill(['is_default' => true])->save();

    // Configure the shop quota explicitly in the test fixture.
    $shopFeature = Feature::where('code', Feature::SHOPS_CODE)->sole();
    $current->features()
        ->where('feature_id', $shopFeature->id)
        ->sole()
        ->forceFill(['limit' => 2])
        ->save();
    $owner = User::factory()->create();
    $previousSubscription = Subscription::factory()->create([
        'user_id' => $owner->id, 'plan_id' => $current->id,
    ]);
    $state = $current->compositionState($current->features()->orderBy('feature_id')->get());

    // Les valeurs sont des fixtures de test et ne sont jamais appliquées aux offres réelles.
    $draft = app(FreePlanTeamQuotaService::class)->update($actor, $current, [
        'expected_state' => $state,
        'expected_latest_version' => $current->version,
        'max_roles' => 4,
        'max_members' => 10,
        'max_carriers' => 2,
        'max_private_couriers' => 3,
    ]);

    expect($draft->version)->toBe($current->version + 1)
        ->and($draft->is_active)->toBeFalse()
        ->and($previousSubscription->fresh()->plan_id)->toBe($current->id)
        ->and(app(FreePlanCatalog::class)->current()->id)->toBe($current->id);

    $activated = app(FreePlanTeamQuotaService::class)->activate(
        $actor, $draft, $draft->compositionState($draft->features()->orderBy('feature_id')->get()),
    );
    expect($activated->is_active)->toBeTrue()
        ->and($activated->is_default)->toBeTrue()
        ->and(app(FreePlanCatalog::class)->current()->id)->toBe($activated->id);

    $features = $activated->features()->with('feature')->get()->keyBy(fn (PlanFeature $row) => $row->feature->code);
    expect($features->get(Feature::SHOPS_CODE)->limit)->toBe(2)
        ->and($features->get(Feature::TEAM_CUSTOM_ROLES_CODE)->limit)->toBe(4)
        ->and($features->get(Feature::TEAM_MEMBERS_CODE)->limit)->toBe(10)
        ->and($features->get(Feature::SHIPPING_CARRIERS_CODE)->limit)->toBe(2)
        ->and($features->get(Feature::SHIPPING_PRIVATE_COURIERS_CODE)->limit)->toBe(3);
    expect($current->fresh()->is_active)->toBeFalse();
});
