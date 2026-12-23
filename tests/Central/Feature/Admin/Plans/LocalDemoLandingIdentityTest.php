<?php

use App\Enums\Central\Tenants\StatusEnum as TenantStatus;
use App\Enums\VerificationStatusEnum;
use App\Models\Central\Tenants\Tenant;
use App\Models\User;
use App\Services\Central\Plans\LocalDemoLandingPlan;
use Illuminate\Support\Facades\Event;
use Stancl\Tenancy\Events\TenantCreated;

test('legacy demo ownership requires an actual receipt and both reserved provisioning identities', function (): void {
    Event::fake([TenantCreated::class]);
    $reviewer = User::factory()->create();
    $owner = User::factory()->create([
        'legal_profile_version' => 1, 'legal_verification_status' => VerificationStatusEnum::VERIFIED,
        'legal_verified_at' => now(), 'legal_verified_by_id' => $reviewer->id, 'email_verified_at' => now(),
    ]);
    $uuid = $owner->uuid;
    expect(LocalDemoLandingPlan::recognizesOwner($owner))->toBeFalse();

    // Proof comes from trusted central history, not a user-supplied UUID or display name.
    activity('central')->performedOn($owner)->event('local_storefront_demo_v1_completed')->log('Historical fixture');
    expect(LocalDemoLandingPlan::recognizesOwner($owner))->toBeFalse();

    Tenant::factory()->create([
        'user_id' => $owner->id, 'slug' => 'demo-atlas',
        'creation_key' => '829911e2-f819-43f3-8254-b53a740bf4ad',
        'status' => TenantStatus::ACTIVE, 'provisioned_at' => now(), 'schema_version' => 'test-ready',
    ]);
    expect(LocalDemoLandingPlan::recognizesOwner($owner))->toBeFalse();
    $nova = Tenant::factory()->create([
        'user_id' => $owner->id, 'slug' => 'demo-nova',
        'creation_key' => 'c65d189e-99c8-4ec3-9c27-43a862d1c3df',
        'status' => TenantStatus::ACTIVE, 'provisioned_at' => now(), 'schema_version' => 'test-ready',
    ]);
    expect(LocalDemoLandingPlan::recognizesOwner($owner))->toBeTrue()
        ->and($owner->fresh()->uuid)->toBe($uuid)
        ->and(LocalDemoLandingPlan::recognizesOwner($reviewer))->toBeFalse();

    // Recognition is not authorization to seed a non-local runtime.
    expect(fn () => app(LocalDemoLandingPlan::class)->ensure($owner))->toThrow(LogicException::class, 'provisioning DEV/STABLE local');
    $nova->forceFill(['status' => TenantStatus::SUSPENDED])->save();
    expect(LocalDemoLandingPlan::recognizesOwner($owner))->toBeFalse();
});

test('the reserved UUID remains valid on a fresh local fixture account', function (): void {
    $reviewer = User::factory()->create();
    $owner = User::factory()->create([
        'uuid' => 'b8d2d152-f6c5-4b9b-88de-17677e295d2a',
        'legal_profile_version' => 1, 'legal_verification_status' => VerificationStatusEnum::VERIFIED,
        'legal_verified_at' => now(), 'legal_verified_by_id' => $reviewer->id, 'email_verified_at' => now(),
    ]);
    expect(LocalDemoLandingPlan::recognizesOwner($owner))->toBeTrue();
    expect(fn () => app(LocalDemoLandingPlan::class)->ensure($owner))->toThrow(LogicException::class, 'provisioning DEV/STABLE local');
});
