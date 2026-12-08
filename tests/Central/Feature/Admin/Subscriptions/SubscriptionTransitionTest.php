<?php

use App\Enums\Central\Billing\TransferStatusEnum;
use App\Enums\Central\Subscriptions\InstallmentStatusEnum;
use App\Enums\Central\Subscriptions\StatusEnum;
use App\Enums\Central\Tenants\StatusEnum as TenantStatus;
use App\Enums\Central\Users\JourneyState;
use App\Enums\VerificationStatusEnum;
use App\Models\Central\Audit\Activity;
use App\Models\Central\Features\Feature;
use App\Models\Central\Plans\Plan;
use App\Models\Central\Plans\PlanFeature;
use App\Models\Central\Roles\Role;
use App\Models\Central\Subscriptions\Subscription;
use App\Models\Central\Tenants\Tenant;
use App\Models\User;
use App\Services\Central\Auth\RegistrationJourney;
use App\Services\Central\Billing\SaasPaymentService;
use App\Services\Central\Subscriptions\DefaultSubscription;
use App\Services\Central\Tenants\TenantProfileProjection;
use App\Services\Central\Tenants\TenantStatusService;
use Database\Seeders\Central\AuthorizationSeeder;
use Database\Seeders\Central\FreePlanSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Stancl\Tenancy\Events\TenantCreated;
use Tests\Support\QuotaFixturesWithoutOuterTransaction;

require_once dirname(__DIR__, 4).'/Support/ManualBillingFixtures.php';
require_once dirname(__DIR__, 4).'/Support/QuotaChoiceFixtures.php';

pest()->use(QuotaFixturesWithoutOuterTransaction::class);

function subscriptionTransitionActor(string $permission): User
{
    test()->seed(AuthorizationSeeder::class);
    $actor = User::factory()->create();
    $actor->assignRole(Role::createWithPermissions('subscription-transition-'.Str::random(10), [$permission => 7]));

    return $actor;
}

test('a scheduled paid period without an obligation is refused while a free period may start', function (): void {
    $subscription = Subscription::factory()->create([
        'status' => StatusEnum::SCHEDULED,
        'agreed_amount' => '250.00',
        'period_starts_at' => now()->subMinute(),
        'period_ends_at' => now()->addMonth(),
    ]);

    expect(app(DefaultSubscription::class)->canStartScheduled($subscription))->toBeFalse();
    $subscription->update(['agreed_amount' => '0.00']);
    expect(app(DefaultSubscription::class)->canStartScheduled($subscription->fresh()))->toBeTrue();
});

test('an expired scheduled target does not leave a quota selection permanently blocked', function (): void {
    $this->seed(FreePlanSeeder::class);
    $owner = User::factory()->create();
    $source = Subscription::factory()->create([
        'user_id' => $owner->id, 'period_starts_at' => now()->subMonths(2), 'period_ends_at' => now()->subMonth(),
    ]);
    $target = Subscription::factory()->create([
        'user_id' => $owner->id, 'status' => StatusEnum::SCHEDULED,
        'period_starts_at' => now()->subMonth(), 'period_ends_at' => now()->subDay(),
    ]);
    DB::table('merchant_quota_choices')->insert([
        'user_id' => $owner->id, 'source_subscription_id' => $source->id,
        'target_subscription_id' => $target->id, 'target_plan_id' => $target->plan_id,
        'stage' => 'shops', 'selections' => '{}', 'version' => 42,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $current = app(DefaultSubscription::class)->ensure($owner);

    expect($source->fresh()->status)->toBe(StatusEnum::EXPIRED)
        ->and($target->fresh()->status)->toBe(StatusEnum::EXPIRED)
        ->and($current->plan->code)->toBe('free')
        ->and(DB::table('merchant_quota_choices')->where('user_id', $owner->id)->exists())->toBeFalse();
    $this->assertDatabaseHas('activity_log', ['event' => 'merchant_quota_choices_invalidated', 'subject_id' => $owner->id]);
});

test('an authorized administrator can immediately cancel a paid subscription and restore the free plan', function (): void {
    $this->seed(FreePlanSeeder::class);
    $actor = subscriptionTransitionActor('saas.subscriptions.deactivate');
    $subscription = Subscription::factory()->create(['period_ends_at' => now()->addMonth(), 'auto_renew' => true]);
    $this->actingAs($actor, 'central')->post(route('central.subscriptions.deactivate', $subscription), [
        'expected_state' => $subscription->transitionState(),
    ])->assertSessionHasNoErrors();

    expect($subscription->fresh()->status)->toBe(StatusEnum::CANCELLED)
        ->and($subscription->fresh()->auto_renew)->toBeFalse()
        ->and($subscription->fresh()->ended_at)->not->toBeNull();
    $current = Subscription::where('user_id', $subscription->user_id)->where('status', StatusEnum::ACTIVE)->firstOrFail();
    expect($current->plan->code)->toBe('free');
});

test('immediate cancellation rejects stale forms, unauthorized users and scheduled changes', function (): void {
    $actor = subscriptionTransitionActor('saas.subscriptions.deactivate');
    $subscription = Subscription::factory()->create(['period_ends_at' => now()->addMonth()]);
    $state = $subscription->transitionState();
    $subscription->update(['auto_renew' => true]);
    $this->actingAs($actor, 'central')->post(route('central.subscriptions.deactivate', $subscription), ['expected_state' => $state])
        ->assertSessionHasErrors('expected_state');
    $reader = subscriptionTransitionActor('saas.subscriptions.view');
    $this->actingAs($reader, 'central')->post(route('central.subscriptions.deactivate', $subscription), ['expected_state' => $subscription->fresh()->transitionState()])
        ->assertForbidden();
    Subscription::factory()->create(['user_id' => $subscription->user_id, 'status' => StatusEnum::SCHEDULED, 'period_starts_at' => now()->addMonth()]);
    $this->actingAs($actor, 'central')->post(route('central.subscriptions.deactivate', $subscription), ['expected_state' => $subscription->fresh()->transitionState()])
        ->assertSessionHasErrors('subscription');
    expect($subscription->fresh()->status)->toBe(StatusEnum::ACTIVE);
});

test('immediate cancellation applies the free quota and preserves suspended shops', function (): void {
    $this->seed(FreePlanSeeder::class);
    Event::fake([TenantCreated::class]);
    $actor = subscriptionTransitionActor('saas.subscriptions.deactivate');
    $reviewer = User::factory()->create();
    $owner = User::factory()->create(['legal_profile_version' => 1, 'legal_verification_status' => VerificationStatusEnum::VERIFIED, 'legal_verified_at' => now(), 'legal_verified_by_id' => $reviewer->id]);
    $subscription = Subscription::factory()->create(['user_id' => $owner->id, 'period_ends_at' => now()->addMonth()]);
    $shops = collect([1, 2, 3])->map(fn (int $priority) => Tenant::factory()->create([
        'user_id' => $subscription->user_id, 'status' => TenantStatus::ACTIVE,
        'schema_version' => 'ready', 'provisioned_at' => now(), 'activation_priority' => $priority,
    ]));
    $suspended = Tenant::factory()->create(['user_id' => $subscription->user_id, 'status' => TenantStatus::SUSPENDED, 'schema_version' => 'ready', 'provisioned_at' => now()]);
    foreach ($shops as $shop) {
        provisionQuotaFixture($shop);
    }
    $this->actingAs($actor, 'central')->post(route('central.subscriptions.deactivate', $subscription), [
        'expected_state' => $subscription->transitionState(),
    ])->assertSessionHasNoErrors();
    expect($subscription->fresh()->status)->toBe(StatusEnum::ACTIVE)
        ->and(Subscription::whereKey($subscription->id)->currentlyEffective()->exists())->toBeFalse()
        ->and($shops[2]->fresh()->status)->toBe(TenantStatus::ACTIVE);
    confirmQuotaFixture($owner, [$shops[0]->uuid, $shops[1]->uuid]);
    expect($subscription->fresh()->status)->toBe(StatusEnum::CANCELLED)
        ->and($shops[0]->fresh()->status)->toBe(TenantStatus::ACTIVE)
        ->and($shops[1]->fresh()->status)->toBe(TenantStatus::ACTIVE)
        ->and($shops[2]->fresh()->status)->toBe(TenantStatus::OVER_QUOTA)
        ->and($suspended->fresh()->status)->toBe(TenantStatus::SUSPENDED);
});

test('a paid subscription is closed only at the end of its current period', function (): void {
    $actor = subscriptionTransitionActor('saas.subscriptions.close');
    $subscription = Subscription::factory()->create(['period_ends_at' => now()->addMonth(), 'auto_renew' => true]);
    $this->actingAs($actor, 'central')->post(route('central.subscriptions.close', $subscription), [
        'expected_state' => $subscription->transitionState(),
    ])->assertSessionHasNoErrors();
    expect($subscription->fresh()->status)->toBe(StatusEnum::ACTIVE)
        ->and($subscription->fresh()->auto_renew)->toBeFalse()
        ->and($subscription->fresh()->ended_at->equalTo($subscription->period_ends_at))->toBeTrue();
});

test('plan changes are scheduled at the end of the paid period', function (): void {
    $f = manualPaymentFixture(issued: false);
    $subscription = $f['subscription'];
    $subscription->forceFill(['status' => StatusEnum::ACTIVE])->save();
    $actor = subscriptionTransitionActor('saas.subscriptions.change');
    $actor->givePermissionTo('saas.payments.validate');
    $plan = Plan::factory()->create(['is_active' => true, 'monthly_price' => '500.00']);
    $this->actingAs($actor, 'central')->post(route('central.subscriptions.change', $subscription), [
        'expected_state' => $subscription->transitionState(), 'plan_uuid' => $plan->uuid,
        'period' => 1, 'expected_amount' => '500.00', 'received' => true, 'reference' => 'TEST-CHANGE', 'occurred_at' => now()->toDateTimeString(), 'operation_key' => (string) Str::uuid(),
    ])->assertSessionHasNoErrors();
    $scheduled = Subscription::where('user_id', $subscription->user_id)->where('status', StatusEnum::SCHEDULED)->firstOrFail();
    expect($subscription->fresh()->status)->toBe(StatusEnum::ACTIVE)
        ->and($scheduled->period_starts_at->equalTo($subscription->period_ends_at))->toBeTrue()
        ->and($scheduled->plan_id)->toBe($plan->id);
});

test('repeating the same plan change does not create a second scheduled subscription', function (): void {
    $f = manualPaymentFixture(issued: false);
    $subscription = $f['subscription'];
    $subscription->forceFill(['status' => StatusEnum::ACTIVE])->save();
    $actor = subscriptionTransitionActor('saas.subscriptions.change');
    $actor->givePermissionTo('saas.payments.validate');
    $plan = Plan::factory()->create(['is_active' => true, 'monthly_price' => '500.00']);
    $input = ['expected_state' => $subscription->transitionState(), 'plan_uuid' => $plan->uuid,
        'period' => 1, 'expected_amount' => '500.00', 'received' => true, 'reference' => 'TEST-CHANGE', 'occurred_at' => now()->toDateTimeString(), 'operation_key' => (string) Str::uuid()];
    $this->actingAs($actor, 'central')->post(route('central.subscriptions.change', $subscription), $input)->assertSessionHasNoErrors();
    $this->post(route('central.subscriptions.change', $subscription), $input)->assertSessionHasNoErrors();
    expect(Subscription::where('user_id', $subscription->user_id)->where('status', StatusEnum::SCHEDULED)->count())->toBe(1);
});

test('a second plan change is refused while another one is scheduled', function (): void {
    $f = manualPaymentFixture(issued: false);
    $subscription = $f['subscription'];
    $subscription->forceFill(['status' => StatusEnum::ACTIVE])->save();
    $actor = subscriptionTransitionActor('saas.subscriptions.change');
    $actor->givePermissionTo('saas.payments.validate');
    $plan = Plan::factory()->create(['is_active' => true, 'monthly_price' => '500.00']);
    $this->actingAs($actor, 'central')->post(route('central.subscriptions.change', $subscription), [
        'expected_state' => $subscription->transitionState(), 'plan_uuid' => $plan->uuid,
        'period' => 1, 'expected_amount' => '500.00', 'received' => true, 'reference' => 'TEST-CHANGE', 'occurred_at' => now()->toDateTimeString(), 'operation_key' => (string) Str::uuid(),
    ])->assertSessionHasNoErrors();
    $this->post(route('central.subscriptions.change', $subscription), [
        'expected_state' => $subscription->fresh()->transitionState(), 'plan_uuid' => $plan->uuid,
        'period' => 1, 'expected_amount' => '500.00', 'received' => true, 'reference' => 'TEST-CHANGE', 'occurred_at' => now()->toDateTimeString(), 'operation_key' => (string) Str::uuid(),
    ])->assertSessionHasErrors('plan_uuid');
    expect(Subscription::where('user_id', $subscription->user_id)->where('status', StatusEnum::SCHEDULED)->count())->toBe(1);
});

test('the scheduled offer becomes current when the previous period ends', function (): void {
    $owner = User::factory()->create();
    $ending = Subscription::factory()->create(['user_id' => $owner->id, 'period_ends_at' => now()->addDay()]);
    $scheduled = Subscription::factory()->create([
        'user_id' => $owner->id, 'status' => StatusEnum::SCHEDULED,
        'started_at' => now()->addDay(), 'period_starts_at' => now()->addDay(), 'period_ends_at' => now()->addMonth(),
    ]);
    $this->travel(2)->days();
    $current = app(DefaultSubscription::class)->ensure($owner);
    expect($ending->fresh()->status)->toBe(StatusEnum::EXPIRED)
        ->and($current->id)->toBe($scheduled->id)
        ->and($current->status)->toBe(StatusEnum::ACTIVE);
});

test('the free offer is restored when a closed paid period ends', function (): void {
    $this->seed(FreePlanSeeder::class);
    $owner = User::factory()->create();
    $ending = Subscription::factory()->create(['user_id' => $owner->id, 'period_ends_at' => now()->addDay(), 'ended_at' => now()->addDay(), 'auto_renew' => false]);
    $this->travel(2)->days();
    $current = app(DefaultSubscription::class)->ensure($owner);
    expect($ending->fresh()->status)->toBe(StatusEnum::EXPIRED)
        ->and($current->plan->code)->toBe('free')
        ->and($current->status)->toBe(StatusEnum::ACTIVE);
});

test('a permitted closure rejects obsolete form state and a different permission', function (): void {
    $actor = subscriptionTransitionActor('saas.subscriptions.close');
    $subscription = Subscription::factory()->create(['period_ends_at' => now()->addMonth()]);
    $state = $subscription->transitionState();
    $subscription->update(['auto_renew' => true]);
    $this->actingAs($actor, 'central')->post(route('central.subscriptions.close', $subscription), ['expected_state' => $state])
        ->assertSessionHasErrors('expected_state');
    $reader = subscriptionTransitionActor('saas.subscriptions.view');
    $this->actingAs($reader, 'central')->post(route('central.subscriptions.close', $subscription), ['expected_state' => $subscription->fresh()->transitionState()])
        ->assertForbidden();
});

test('a verified payment cannot be rejected while quota choices are pending', function (): void {
    Event::fake([TenantCreated::class]);
    $this->freezeTime();
    $plan = Plan::factory()->create();
    $feature = Feature::factory()->create(['code' => 'shops', 'is_active' => true]);
    PlanFeature::factory()->create(['plan_id' => $plan->id, 'feature_id' => $feature->id, 'is_active' => true, 'limit' => 1]);
    $f = manualPaymentFixture(future: true, plan: $plan);
    $owner = $f['owner'];
    $target = $f['subscription'];
    $source = Subscription::factory()->create(['user_id' => $owner->id, 'period_ends_at' => $target->period_starts_at]);
    $first = Tenant::factory()->create(['user_id' => $owner->id, 'status' => TenantStatus::ACTIVE, 'schema_version' => 'ready', 'provisioned_at' => now()]);
    $second = Tenant::factory()->create(['user_id' => $owner->id, 'status' => TenantStatus::ACTIVE, 'schema_version' => 'ready', 'provisioned_at' => now()]);
    provisionQuotaFixture($first);
    provisionQuotaFixture($second);
    $payment = app(SaasPaymentService::class)->recordCashPayment($f['actor'], $f['invoice'], [...manualExternalPayload(), 'received' => true]);
    $this->travel(2)->days();
    app(DefaultSubscription::class)->ensure($owner);
    $pending = DB::table('merchant_quota_choices')->where('user_id', $owner->id)->sole();
    expect($pending->target_subscription_id)->toBe($target->id)
        ->and($pending->stage)->toBe('shops')
        ->and($f['actor']->can('saas.payments.reject'))->toBeTrue();
    $invoiceBefore = $f['invoice']->fresh()->getAttributes();
    $sourceBefore = $source->fresh()->getAttributes();
    $targetBefore = $target->fresh()->getAttributes();

    $this->actingAs($f['actor'], 'central')->post(route('central.payments.reject', $payment), [
        'expected_state' => $payment->managementState(), 'reason' => 'Refus de test',
    ])->assertForbidden();

    expect($payment->fresh()->getAttribute('transfer_status'))->toBe(TransferStatusEnum::VERIFIED)
        ->and($f['due']->fresh()->installment_status)->toBe(InstallmentStatusEnum::PAID)
        ->and($f['invoice']->fresh()->getAttributes())->toBe($invoiceBefore)
        ->and($source->fresh()->getAttributes())->toBe($sourceBefore)
        ->and($target->fresh()->getAttributes())->toBe($targetBefore)
        ->and(DB::table('merchant_quota_choices')->where('user_id', $owner->id)->sole())->toEqual($pending)
        ->and($first->fresh()->status)->toBe(TenantStatus::ACTIVE)
        ->and($second->fresh()->status)->toBe(TenantStatus::ACTIVE)
        ->and(Activity::forSubject($payment)->where('event', SaasPaymentService::REJECTED)->exists())->toBeFalse();

    confirmQuotaFixture($owner, [$first->uuid]);
    expect($target->fresh()->status)->toBe(StatusEnum::ACTIVE)
        ->and($first->fresh()->status)->toBe(TenantStatus::ACTIVE)
        ->and($second->fresh()->status)->toBe(TenantStatus::OVER_QUOTA);
});

test('a due change applies the new quota while preserving suspended shops', function (): void {
    Event::fake([TenantCreated::class]);
    $reviewer = User::factory()->create();
    $owner = User::factory()->create(['legal_profile_version' => 1, 'legal_verification_status' => VerificationStatusEnum::VERIFIED, 'legal_verified_at' => now(), 'legal_verified_by_id' => $reviewer->id]);
    $current = Subscription::factory()->create(['user_id' => $owner->id, 'period_ends_at' => now()->addDay()]);
    $plan = Plan::factory()->create();
    $feature = Feature::factory()->create(['code' => 'shops', 'is_active' => true]);
    PlanFeature::factory()->create(['plan_id' => $plan->id, 'feature_id' => $feature->id, 'is_active' => true, 'limit' => 1]);
    $scheduled = Subscription::factory()->create(['user_id' => $owner->id, 'plan_id' => $plan->id, 'status' => StatusEnum::SCHEDULED,
        'started_at' => now()->addDay(), 'period_starts_at' => now()->addDay(), 'period_ends_at' => now()->addMonth()]);
    $first = Tenant::factory()->create(['user_id' => $owner->id, 'status' => TenantStatus::ACTIVE, 'schema_version' => 'ready', 'provisioned_at' => now(), 'activation_priority' => 1]);
    $second = Tenant::factory()->create(['user_id' => $owner->id, 'status' => TenantStatus::ACTIVE, 'schema_version' => 'ready', 'provisioned_at' => now(), 'activation_priority' => 2]);
    $suspended = Tenant::factory()->create(['user_id' => $owner->id, 'status' => TenantStatus::SUSPENDED, 'schema_version' => 'ready', 'provisioned_at' => now()]);
    provisionQuotaFixture($first);
    provisionQuotaFixture($second);
    $this->travel(2)->days();
    app(TenantStatusService::class)->synchronizeSubscription($owner);
    expect($current->fresh()->status)->toBe(StatusEnum::ACTIVE)
        ->and(Subscription::whereKey($current->id)->currentlyEffective()->exists())->toBeFalse()
        ->and($scheduled->fresh()->status)->toBe(StatusEnum::SCHEDULED)
        ->and($second->fresh()->status)->toBe(TenantStatus::ACTIVE);
    confirmQuotaFixture($owner, [$first->uuid]);
    expect($current->fresh()->status)->toBe(StatusEnum::EXPIRED)
        ->and($scheduled->fresh()->status)->toBe(StatusEnum::ACTIVE)
        ->and($first->fresh()->status)->toBe(TenantStatus::ACTIVE)
        ->and($second->fresh()->status)->toBe(TenantStatus::OVER_QUOTA)
        ->and($suspended->fresh()->status)->toBe(TenantStatus::SUSPENDED);
});

test('resolving an effective subscription directly also reconciles its shop quota', function (): void {
    Event::fake([TenantCreated::class]);
    $owner = User::factory()->create([
        'legal_profile_version' => 1, 'legal_verification_status' => VerificationStatusEnum::VERIFIED,
        'legal_verified_at' => now(), 'legal_verified_by_id' => User::factory()->create()->id,
    ]);
    Subscription::factory()->create(['user_id' => $owner->id, 'period_ends_at' => now()->addDay()]);
    $plan = Plan::factory()->create();
    $feature = Feature::factory()->create(['code' => 'shops', 'is_active' => true]);
    PlanFeature::factory()->create(['plan_id' => $plan->id, 'feature_id' => $feature->id, 'is_active' => true, 'limit' => 1]);
    Subscription::factory()->create([
        'user_id' => $owner->id, 'plan_id' => $plan->id, 'status' => StatusEnum::SCHEDULED,
        'started_at' => now()->addDay(), 'period_starts_at' => now()->addDay(), 'period_ends_at' => now()->addMonth(),
    ]);
    $first = Tenant::factory()->create(['user_id' => $owner->id, 'status' => TenantStatus::ACTIVE,
        'schema_version' => 'ready', 'provisioned_at' => now(), 'activation_priority' => 1]);
    $second = Tenant::factory()->create(['user_id' => $owner->id, 'status' => TenantStatus::ACTIVE,
        'schema_version' => 'ready', 'provisioned_at' => now(), 'activation_priority' => 2]);
    provisionQuotaFixture($first);
    provisionQuotaFixture($second);
    $this->travel(2)->days();

    app(DefaultSubscription::class)->ensure($owner);
    $pending = DB::table('merchant_quota_choices')->where('user_id', $owner->id)->first();
    app(TenantStatusService::class)->synchronizeSubscription($owner);
    expect(DB::table('merchant_quota_choices')->where('user_id', $owner->id)->count())->toBe(1)
        ->and(DB::table('merchant_quota_choices')->where('user_id', $owner->id)->value('version'))->toBe($pending->version)
        ->and($second->fresh()->status)->toBe(TenantStatus::ACTIVE);
    confirmQuotaFixture($owner, [$first->uuid]);

    expect($first->fresh()->status)->toBe(TenantStatus::ACTIVE);
    expect($second->fresh()->status)->toBe(TenantStatus::OVER_QUOTA);
    Event::assertDispatchedTimes(TenantCreated::class, 2);
});

test('a trial expires at the first applicable deadline', function (?int $periodDays, int $trialDays): void {
    $this->seed(FreePlanSeeder::class);
    $this->freezeTime();
    $owner = User::factory()->create();
    $trialEnd = now()->addDays($trialDays)->startOfSecond();
    $expectedEnd = now()->addDay()->startOfSecond();
    $trial = Subscription::factory()->create([
        'user_id' => $owner->id, 'status' => StatusEnum::TRIAL,
        'trial_ends_at' => $trialEnd, 'period_ends_at' => $periodDays === null ? null : now()->addDays($periodDays)->startOfSecond(),
    ]);
    $this->travel(1)->days();

    app(TenantStatusService::class)->synchronizeSubscription($owner);

    expect($trial->fresh()->status)->toBe(StatusEnum::EXPIRED);
    expect($trial->fresh()->ended_at->equalTo($expectedEnd))->toBeTrue();
    expect(Subscription::where('user_id', $owner->id)->where('status', StatusEnum::ACTIVE)->sole()->plan->code)->toBe('free');
})->with([
    'trial before billing period' => [30, 1],
    'trial without billing end' => [null, 1],
    'billing period before trial' => [1, 30],
]);

test('an unavailable shop does not break the merchant journey when a subscription expires', function (): void {
    $this->seed(FreePlanSeeder::class);
    Event::fake([TenantCreated::class]);
    $owner = User::factory()->create([
        'legal_profile_version' => 1, 'legal_verification_status' => VerificationStatusEnum::VERIFIED,
        'legal_verified_at' => now(), 'legal_verified_by_id' => User::factory()->create()->id,
    ]);
    Subscription::factory()->create(['user_id' => $owner->id, 'period_ends_at' => now()->addDay()]);
    $shop = Tenant::factory()->create(['user_id' => $owner->id, 'status' => TenantStatus::ACTIVE,
        'schema_version' => 'ready', 'provisioned_at' => now()]);
    $this->travel(2)->days();

    expect(app(RegistrationJourney::class)->state($owner))->toBe(JourneyState::PREPARING);

    expect($shop->fresh()->status)->toBe(TenantStatus::INACTIVE);
    Event::assertDispatchedTimes(TenantCreated::class, 1);
});

test('a quota reconciliation failure rolls back the subscription transition and its audit', function (): void {
    $this->seed(FreePlanSeeder::class);
    $owner = User::factory()->create();
    $subscription = Subscription::factory()->create(['user_id' => $owner->id, 'period_ends_at' => now()->addDay()]);
    $before = Activity::count();
    Event::listen(DefaultSubscription::EFFECTIVE_CHANGED, fn () => throw new RuntimeException('Quota reconciliation failed'));
    $this->travel(2)->days();

    expect(fn () => app(DefaultSubscription::class)->ensure($owner))->toThrow(RuntimeException::class, 'Quota reconciliation failed');

    expect($subscription->fresh()->status)->toBe(StatusEnum::ACTIVE);
    expect(Subscription::where('user_id', $owner->id)->count())->toBe(1);
    expect(Activity::count())->toBe($before);
});

test('an unavailable priority shop does not consume a place belonging to a prepared shop', function (): void {
    Event::fake([TenantCreated::class]);
    $actor = subscriptionTransitionActor('saas.tenants.activate');
    $owner = User::factory()->create([
        'legal_profile_version' => 1, 'legal_verification_status' => VerificationStatusEnum::VERIFIED,
        'legal_verified_at' => now(), 'legal_verified_by_id' => User::factory()->create()->id,
    ]);
    Subscription::factory()->create(['user_id' => $owner->id, 'period_ends_at' => now()->addDay()]);
    $plan = Plan::factory()->create();
    $feature = Feature::factory()->create(['code' => 'shops', 'is_active' => true]);
    PlanFeature::factory()->create(['plan_id' => $plan->id, 'feature_id' => $feature->id, 'is_active' => true, 'limit' => 1]);
    Subscription::factory()->create([
        'user_id' => $owner->id, 'plan_id' => $plan->id, 'status' => StatusEnum::SCHEDULED,
        'started_at' => now()->addDay(), 'period_starts_at' => now()->addDay(), 'period_ends_at' => now()->addMonth(),
    ]);
    $unavailable = Tenant::factory()->create(['user_id' => $owner->id, 'status' => TenantStatus::ACTIVE,
        'schema_version' => 'ready', 'provisioned_at' => now(), 'activation_priority' => 1]);
    $prepared = Tenant::factory()->create(['user_id' => $owner->id, 'status' => TenantStatus::OVER_QUOTA,
        'schema_version' => 'ready', 'provisioned_at' => now(), 'activation_priority' => 2]);
    $projection = $this->mock(TenantProfileProjection::class);
    $projection->shouldReceive('assertPrepared')->once()->withArgs(fn ($shop) => $shop->id === $unavailable->id)
        ->andThrow(ValidationException::withMessages(['tenant' => 'Base non préparée.']));
    $projection->shouldReceive('assertPrepared')->twice()->withArgs(fn ($shop, $shopOwner) => $shop->id === $prepared->id && $shopOwner->id === $owner->id);
    $this->travel(2)->days();

    app(DefaultSubscription::class)->ensure($owner);

    expect($unavailable->fresh()->status)->toBe(TenantStatus::INACTIVE);
    expect($prepared->fresh()->status)->toBe(TenantStatus::OVER_QUOTA);
    $this->actingAs($actor, 'central')->post(route('central.tenants.activate', $prepared), [
        'expected_status' => TenantStatus::OVER_QUOTA->value,
    ])->assertSessionHasNoErrors();
    expect($prepared->fresh()->status)->toBe(TenantStatus::ACTIVE);
    Event::assertDispatchedTimes(TenantCreated::class, 2);
});
