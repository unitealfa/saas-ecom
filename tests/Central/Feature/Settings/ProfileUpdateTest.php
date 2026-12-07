<?php

use App\Enums\Central\Users\StatusEnum;
use App\Enums\VerificationStatusEnum;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

test('profile page is displayed', function () {
    $this->actingAs($user = User::factory()->create());

    $this->get(route('profile.edit'))->assertOk();
});

test('profile information can be updated', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.profile')
        ->set('name', 'Test User')
        ->set('email', 'test@example.com')
        ->call('updateProfileInformation');

    $response->assertHasNoErrors();

    $user->refresh();

    expect($user->name)->toEqual('Test User');
    expect($user->email)->toEqual('test@example.com');
    expect($user->email_verified_at)->toBeNull();
});

test('email verification status is unchanged when email address is unchanged', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.profile')
        ->set('name', 'Test User')
        ->set('email', $user->email)
        ->call('updateProfileInformation');

    $response->assertHasNoErrors();

    expect($user->refresh()->email_verified_at)->not->toBeNull();
});

test('saving an unchanged personal profile preserves the identity and administrative state', function (): void {
    $user = User::factory()->create();
    $identity = [$user->first_name, $user->last_name, $user->legal_profile_version, $user->status];
    $this->actingAs($user, 'central');
    Livewire::test('pages::settings.profile')->call('updateProfileInformation')->assertHasNoErrors();
    $user->refresh();
    expect([$user->first_name, $user->last_name, $user->legal_profile_version, $user->status])->toBe($identity);
});

test('user can delete their account', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser');

    $response
        ->assertHasNoErrors()
        ->assertRedirect('/');

    $this->assertSoftDeleted('users', ['id' => $user->id]);
    expect(auth()->check())->toBeFalse();
});

test('correct password must be provided to delete account', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'wrong-password')
        ->call('deleteUser');

    $response->assertHasErrors(['password']);

    expect($user->fresh())->not->toBeNull();
});

test('personal name and email changes retain merchant approval and only reset the email proof', function (): void {
    Notification::fake();
    $validator = User::factory()->create();
    $user = User::factory()->create([
        'legal_profile_version' => 1,
        'legal_verification_status' => VerificationStatusEnum::VERIFIED,
        'legal_verified_at' => now(),
        'legal_verified_by_id' => $validator->id,
    ]);
    $verifiedAt = $user->legal_verified_at;
    $this->actingAs($user, 'central');
    Livewire::test('pages::settings.profile')->set('name', 'Nom corrigé')
        ->set('email', 'updated-profile@example.test')->call('updateProfileInformation')->assertHasNoErrors();
    $user->refresh();
    expect($user->status)->toBe(StatusEnum::ACTIVE)
        ->and($user->legal_verification_status)->toBe(VerificationStatusEnum::VERIFIED)
        ->and($user->legal_verified_at)->toEqual($verifiedAt)
        ->and($user->email_verified_at)->toBeNull()
        ->and($user->legal_profile_version)->toBe(2);
    $this->get(route('verification.notice'))->assertOk();
});
