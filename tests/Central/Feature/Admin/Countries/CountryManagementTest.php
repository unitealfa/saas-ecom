<?php

use App\Models\Central\Countries\Country;
use App\Models\Central\Roles\Role;
use App\Models\User;
use Database\Seeders\Central\AuthorizationSeeder;
use Database\Seeders\Central\CountrySeeder;
use Database\Seeders\Central\FreePlanSeeder;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CommittedAccountMail;

pest()->use(CommittedAccountMail::class);

beforeEach(function (): void {
    $this->seed([CountrySeeder::class, AuthorizationSeeder::class]);
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Role::findByName('root', 'central'));
    Notification::fake();
});

test('controller corrections redirect country writers without listing access to the dashboard', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole(Role::createWithPermissions('country-creator-only', ['saas.countries.create' => 9999]));
    $this->actingAs($actor, 'central')->post(route('central.countries.store'), [
        'code' => 'TN', 'name_fr' => 'Tunisie', 'name_en' => 'Tunisia',
    ])->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));
    $this->get(route('central.countries.index'))->assertForbidden();
});

test('countries have independent creation editing activation and removal permissions', function (): void {
    $editor = User::factory()->create();
    $editor->assignRole(Role::createWithPermissions('country-editor', ['saas.countries.update' => 7]));
    $country = Country::where('code', 'FR')->firstOrFail();
    $this->actingAs($editor, 'central')->get(route('central.countries.index'))->assertForbidden();
    $editor->givePermissionTo('saas.countries.view');
    $this->get(route('central.countries.index'))->assertOk();
    $this->get(route('central.countries.edit', $country))->assertOk();
    $this->put(route('central.countries.update', $country), [
        'code' => 'FR', 'name_fr' => 'France modifiée', 'name_en' => 'France', 'name_ar' => 'فرنسا',
    ])->assertSessionHasNoErrors();
    expect($country->fresh()->name_fr)->toBe('France modifiée');
    $this->post(route('central.countries.store'), [
        'code' => 'TN', 'name_fr' => 'Tunisie', 'name_en' => 'Tunisia',
    ])->assertForbidden();
    $this->patch(route('central.countries.activate', $country), ['is_active' => true])->assertForbidden();
    $this->delete(route('central.countries.destroy', $country))->assertForbidden();
});

test('country actions displayed before revocation cannot be executed afterwards', function (): void {
    $editor = User::factory()->create();
    $editor->assignRole(Role::createWithPermissions('country-view-update', ['saas.countries.view' => 7, 'saas.countries.update' => 7]));
    $country = Country::where('code', 'FR')->firstOrFail();

    $this->actingAs($editor, 'central')->get(route('central.countries.index'))
        ->assertOk()->assertSee(route('central.countries.edit', $country), false);
    $editor->revokePermissionTo('saas.countries.update');
    $this->actingAs($editor->fresh(), 'central')->put(route('central.countries.update', $country), [
        'code' => 'FR', 'name_fr' => 'France', 'name_en' => 'France',
    ])->assertForbidden();
});

test('a new country starts inactive and active selection is enforced during registration', function (): void {
    $this->seed(FreePlanSeeder::class);
    $this->actingAs($this->admin, 'central')->post(route('central.countries.store'), [
        'code' => ' tn ', 'name_fr' => 'Tunisie', 'name_en' => 'Tunisia', 'name_ar' => 'تونس',
    ])->assertSessionHasNoErrors();
    $country = Country::where('code', 'TN')->firstOrFail();
    expect($country->is_active)->toBeFalse();
    $this->patch(route('central.countries.activate', $country), ['is_active' => true])->assertSessionHasNoErrors();
    expect($country->fresh()->is_active)->toBeTrue();
    $this->post(route('logout'))->assertRedirect();
    $this->get(route('register'))->assertOk()->assertSee($country->uuid);
    $this->post(route('register.store'), [
        'last_name' => 'Country Owner', 'email' => 'country-owner@example.test',
        'phone' => '20123456',
        'password' => 'password', 'password_confirmation' => 'password', 'country_uuid' => $country->uuid,
    ])->assertSessionHasNoErrors();
    expect(User::where('email', 'country-owner@example.test')->firstOrFail()->country_id)->toBe($country->id);
    Notification::assertSentTo(User::where('email', 'country-owner@example.test')->firstOrFail(), VerifyEmail::class);
})->group('committed-account-mail');

test('inactive countries and archived codes cannot be selected or silently reused', function (): void {
    $france = Country::where('code', 'FR')->firstOrFail();
    $this->get(route('register'))->assertOk()->assertDontSee('value="'.$france->uuid.'"', escape: false);
    $this->post(route('register.store'), [
        'last_name' => 'Rejected Owner', 'email' => 'inactive@example.test',
        'password' => 'password', 'password_confirmation' => 'password', 'country_uuid' => $france->uuid,
    ])->assertSessionHasErrors('country_uuid');
    expect(User::where('email', 'inactive@example.test')->exists())->toBeFalse();
    $this->actingAs($this->admin, 'central')->delete(route('central.countries.destroy', $france))->assertSessionHasNoErrors();
    expect($france->fresh()->trashed())->toBeTrue();
    $this->post(route('central.countries.store'), [
        'code' => 'FR', 'name_fr' => 'France', 'name_en' => 'France',
    ])->assertSessionHasErrors('code');
});

test('countries referenced by accounts are retained and their code stays stable', function (): void {
    $country = Country::whereKey($this->admin->country_id)->firstOrFail();
    $this->actingAs($this->admin, 'central')->delete(route('central.countries.destroy', $country))
        ->assertSessionHasErrors('country');
    $this->put(route('central.countries.update', $country), [
        'code' => 'XX', 'name_fr' => 'Algérie', 'name_en' => 'Algeria',
    ])->assertSessionHasErrors('code');
    expect($country->fresh()->trashed())->toBeFalse();
    expect($country->fresh()->code)->toBe('DZ');
    $this->patch(route('central.countries.activate', $country), ['is_active' => false])->assertSessionHasNoErrors();
    expect($this->admin->fresh()->country_id)->toBe($country->id);
});

test('an expired country action no longer grants access to its module', function (): void {
    $editor = User::factory()->create();
    $role = Role::createWithPermissions('country-temporary', ['saas.countries.update' => 1]);
    $editor->assignRole($role);
    $editor->roles()->updateExistingPivot($role->id, ['assigned_at' => now()->subDays(2)]);
    $this->actingAs($editor, 'central')->get(route('central.countries.index'))->assertForbidden();
});
