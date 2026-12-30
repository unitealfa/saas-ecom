<?php

use App\Models\Central\Features\Feature;
use App\Models\Central\Plans\Plan;
use App\Models\Central\Plans\PlanFeature;
use App\Models\Central\Roles\Role;
use App\Models\Central\Subscriptions\Subscription;
use App\Models\User;
use Database\Seeders\Central\AuthorizationSeeder;
use Illuminate\Support\Str;

function planInterfaceActor(array $permissions): User
{
    test()->seed(AuthorizationSeeder::class);
    $actor = User::factory()->create();
    $actor->assignRole(Role::createWithPermissions('plan-interface-'.Str::random(10), array_fill_keys($permissions, 7)));

    return $actor;
}

test('plan pages require consultation permission and show versions', function (): void {
    $plan = Plan::factory()->create(['name' => 'Offre Exemple']);
    $reader = planInterfaceActor(['saas.plans.view']);
    $this->actingAs($reader, 'central')->get(route('central.plan-pages.index'))->assertOk()->assertSee('Offre Exemple');
    $this->get(route('central.plan-pages.show', $plan))->assertOk()->assertSee('Fonctionnalités et quotas');
    $this->get(route('central.plan-pages.create'))->assertForbidden();
});

test('plan details show the configured quantity quota including unlimited quotas', function (): void {
    $plan = Plan::factory()->create();
    $limited = Feature::factory()->create(['name' => 'Livreurs privés', 'unit' => 'livreurs']);
    $unlimited = Feature::factory()->create(['name' => 'Transporteurs', 'unit' => 'transporteurs']);
    PlanFeature::factory()->create(['plan_id' => $plan->id, 'feature_id' => $limited->id, 'limit' => 4]);
    PlanFeature::factory()->create(['plan_id' => $plan->id, 'feature_id' => $unlimited->id, 'limit' => null]);
    $actor = planInterfaceActor(['saas.plans.view']);

    $this->actingAs($actor, 'central')->get(route('central.plan-pages.show', $plan))->assertOk()
        ->assertSee('Quota : 4 livreurs')
        ->assertSee('Quota : Illimité');
});

test('the plan details page edits information only in the new version dialog', function (): void {
    $plan = Plan::factory()->create(['code' => 'example', 'name' => 'Avant']);
    $actor = planInterfaceActor(['saas.plans.view', 'saas.plans.update', 'saas.plans.versions.create']);
    $url = route('central.plan-pages.show', $plan);

    $this->actingAs($actor, 'central')->get($url)->assertOk()
        ->assertDontSee('name="monthly_price"', false)
        ->assertSee('name="draft[information][monthly_price]"', false);
    $this->put($url, ['name' => 'Après'])->assertStatus(405);
    expect($plan->refresh()->name)->toBe('Avant');
});

test('used and free plan versions cannot be edited', function (): void {
    $actor = planInterfaceActor(['saas.plans.update']);
    $plan = Plan::factory()->create();
    Subscription::factory()->create(['user_id' => User::factory()->create()->id, 'plan_id' => $plan->id]);
    $data = ['name' => 'Nouveau', 'description' => null, 'monthly_price' => '1.00', 'annual_price' => '10.00', 'expected_state' => $plan->compositionState($plan->features)];
    $this->actingAs($actor, 'central')->putJson(route('central.plans.update', $plan), $data)->assertUnprocessable();
    $free = Plan::factory()->create(['code' => 'free']);
    $this->putJson(route('central.plans.update', $free), $data)->assertForbidden();
});

test('the version form submits selected features and quotas', function (): void {
    $actor = planInterfaceActor(['saas.plans.view', 'saas.plans.versions.create', 'saas.plans.features.update']);
    $plan = Plan::factory()->create();
    $feature = Feature::factory()->create(['is_active' => true]);
    $this->actingAs($actor, 'central')->post(route('central.plan-pages.versions.store', $plan), [
        'expected_state' => $plan->compositionState($plan->features), 'expected_latest_version' => $plan->version,
        'draft' => ['preview' => '1', 'edit_features' => '1',
            'selected' => [$feature->uuid], 'enabled' => [$feature->uuid => '1'], 'limits' => [$feature->uuid => '12']],
    ])->assertSessionHasNoErrors()->assertRedirect();
    expect(Plan::where('code', $plan->code)->where('version', 2)->sole()->features()->sole()->limit)->toBe(12)
        ->and($plan->features()->count())->toBe(0);
});

test('the composition form preserves choices and a rejected quota after validation failure', function (): void {
    $actor = planInterfaceActor(['saas.plans.view', 'saas.plans.versions.create', 'saas.plans.features.update']);
    $plan = Plan::factory()->create();
    $feature = Feature::factory()->create(['is_active' => true]);
    $url = route('central.plan-pages.show', $plan);

    $this->actingAs($actor, 'central')->from($url)
        ->post(route('central.plan-pages.versions.store', $plan), [
            'expected_state' => $plan->compositionState($plan->features), 'expected_latest_version' => $plan->version,
            'draft' => ['preview' => '1', 'edit_features' => '1',
                'selected' => [$feature->uuid], 'enabled' => [$feature->uuid => '1'], 'limits' => [$feature->uuid => '-1']],
        ])->assertRedirect($url)->assertSessionHasErrors('features.0.limit');

    $response = $this->get($url)->assertOk();
    $response->assertSee('name="draft[selected][]" value="'.$feature->uuid.'" checked', false);
    $response->assertSee('name="draft[enabled]['.$feature->uuid.']" value="1" checked', false);
    $response->assertSee('name="draft[limits]['.$feature->uuid.']" value="-1"', false);
    expect($plan->features()->count())->toBe(0);
});

test('malformed previous composition input still renders the form safely', function (): void {
    $actor = planInterfaceActor(['saas.plans.view', 'saas.plans.features.update']);
    $plan = Plan::factory()->create();
    $feature = Feature::factory()->create(['is_active' => true]);

    $this->actingAs($actor, 'central')->withSession(['_old_input' => [
        '_composition' => '1', 'selected' => 'invalid', 'enabled' => 'invalid',
        'limits' => [$feature->uuid => ['invalid']],
    ]])->get(route('central.plan-pages.show', $plan))->assertOk();
});
