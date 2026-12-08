<?php

use App\Enums\Central\Users\StatusEnum;
use App\Enums\VerificationStatusEnum;
use App\Models\Central\Plans\Plan;
use App\Models\Central\Subscriptions\Subscription;
use App\Models\User;
use Database\Seeders\Central\FreePlanSeeder;
use Illuminate\Support\Facades\DB;

test('a pending merchant must complete choices and may still log out', function () {
    $owner = User::factory()->create([
        'status' => StatusEnum::ACTIVE, 'legal_verified_at' => now(), 'legal_verified_by_id' => User::factory()->create()->id,
        'legal_verification_status' => VerificationStatusEnum::VERIFIED, 'legal_profile_version' => 1,
    ]);
    $subscription = Subscription::factory()->create(['user_id' => $owner->id]);
    DB::table('merchant_quota_choices')->insert([
        'user_id' => $owner->id, 'source_subscription_id' => $subscription->id,
        'target_subscription_id' => $subscription->id, 'target_plan_id' => $subscription->plan_id,
        'stage' => 'confirm', 'version' => 8, 'selections' => '{}',
    ]);
    $this->withoutVite();
    $this->actingAs($owner, 'central')->get(route('owner.billing.index'))->assertRedirectToRoute('owner.quota-choices.show');
    $this->getJson(route('dashboard'))->assertForbidden()->assertJsonPath('redirect', route('owner.quota-choices.show'));
    $this->post(route('owner.quota-choices.restore'))->assertRedirectToRoute('owner.quota-choices.show');
    $this->get(route('owner.quota-choices.show'))->assertOk()->assertSee('Appliquer mes choix')->assertSee('Se déconnecter');
    $this->post(route('owner.quota-choices.restart'), ['version' => 7])->assertConflict();
    $this->post(route('owner.quota-choices.restart'), ['version' => 8])->assertRedirectToRoute('owner.quota-choices.show');
    $this->assertDatabaseHas('merchant_quota_choices', ['user_id' => $owner->id, 'stage' => 'shops', 'version' => 9]);
    $this->post(route('logout'))->assertRedirect();
    $this->assertGuest('central');
});

test('pending quota choices never extend expired subscription entitlements', function () {
    $this->freezeTime();
    $this->seed(FreePlanSeeder::class);

    $owner = User::factory()->create([
        'status' => StatusEnum::ACTIVE,
        'legal_verified_at' => now(),
        'legal_verified_by_id' => User::factory()->create()->id,
        'legal_verification_status' => VerificationStatusEnum::VERIFIED,
        'legal_profile_version' => 1,
    ]);

    $subscription = Subscription::factory()->create([
        'user_id' => $owner->id,
        'status' => App\Enums\Central\Subscriptions\StatusEnum::ACTIVE,
        'period_starts_at' => now()->subMonth(),
        'period_ends_at' => now()->addDay(),
    ]);

    DB::table('merchant_quota_choices')->insert([
        'user_id' => $owner->id,
        'source_subscription_id' => $subscription->id,
        'target_plan_id' => Plan::where('code', 'free')->sole()->id,
        'stage' => 'shops',
        'version' => 8,
        'selections' => '{}',
    ]);

    expect(Subscription::whereKey($subscription->id)
        ->currentlyEffective()->exists())->toBeTrue();

    $this->travel(2)->days();

    expect(Subscription::whereKey($subscription->id)
        ->currentlyEffective()->exists())->toBeFalse();

    expect($subscription->fresh()->status)
        ->toBe(App\Enums\Central\Subscriptions\StatusEnum::ACTIVE);

    $this->assertDatabaseHas('merchant_quota_choices', [
        'user_id' => $owner->id,
        'source_subscription_id' => $subscription->id,
    ]);

    $this->withoutVite();

    $this->actingAs($owner, 'central')
        ->get(route('owner.quota-choices.show'))
        ->assertOk();

    $this->getJson(route('dashboard'))
        ->assertForbidden();
});
