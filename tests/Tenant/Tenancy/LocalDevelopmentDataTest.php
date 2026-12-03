<?php

use App\Enums\Central\Tenants\StatusEnum;
use App\Models\Central\Audit\Activity;
use App\Models\Central\Roles\Role;
use App\Models\Tenant;
use App\Models\Tenant\Users\User as ShopUser;
use App\Models\User;
use App\Services\Central\Authorization\CentralUserAccess;
use App\Services\Central\Tenants\TenantProvisioner;
use Database\Seeders\Central\AuthorizationSeeder;
use Database\Seeders\Central\CountrySeeder;
use Database\Seeders\Central\LocalDevelopmentSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Stancl\Tenancy\Events\TenantCreated;
use Tests\TestCase;

// The former full demonstration seeder is absent from the current application.
// Test its current replacement (local administrator initialization) separately
// from the real tenant provisioner. The historical commerce fixture contract
// requires a separate, explicitly authorized reconstruction.
beforeEach(function (): void {
    isolateLocalFixtureStorage();
    config(['tenancy.database.suffix' => '', 'tenancy.saas_base_domain' => 'aydra.localhost']);
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    $this->seed([CountrySeeder::class, AuthorizationSeeder::class]);
});

afterEach(function (): void {
    tenancy()->end();
    foreach (Tenant::withTrashed()->get() as $tenant) {
        TestCase::dropIsolatedMysqlDatabase($tenant->database()->getName());
    }
    cleanLocalFixtureStorage();
});

test('local administrator initialization is atomic and idempotent without demo commerce data', function (): void {
    // Fail after the role assignment, while its audit is being persisted.
    $failOnce = true;
    Event::listen('eloquent.creating: '.Activity::class, function (Activity $activity) use (&$failOnce): void {
        if ($failOnce && $activity->getAttribute('event') === 'roles_assigned') {
            $failOnce = false;
            throw new LogicException('Local role assignment audit failed.');
        }
    });
    expect(fn () => $this->seed(LocalDevelopmentSeeder::class))
        ->toThrow(LogicException::class, 'Local role assignment audit failed.');
    expect(User::withTrashed()->count())->toBe(0);
    $this->assertDatabaseCount('model_has_roles', 0);
    $this->seed(LocalDevelopmentSeeder::class);
    $admin = User::withTrashed()->sole();
    $root = Role::forCentralGuard()->where('is_super_admin', true)->sole();
    expect($admin->email)->toBe('admin@example.test');
    expect($admin->hasVerifiedEmail())->toBeTrue();
    expect($admin->roles()->sole()->id)->toBe($root->id);
    expect($root->is_system)->toBeTrue()->and($root->is_protected)->toBeTrue();
    expect(app(CentralUserAccess::class)->isSuperAdmin($admin))->toBeTrue();
    expect(Hash::check('LocalTest!2026-Owner', $admin->password))->toBeTrue();
    $admin->update(['password' => 'changed-only-for-test']);
    $identity = [$admin->id, $admin->uuid, $admin->password];
    $this->seed(LocalDevelopmentSeeder::class);
    $again = User::withTrashed()->sole();
    expect([$again->id, $again->uuid, $again->password])->toBe($identity);
    expect($again->roles()->sole()->id)->toBe($root->id);
    $this->assertDatabaseCount('tenants', 0);
    $this->assertDatabaseCount('domains', 0);
    $this->assertDatabaseCount('saas_invoices', 0);
    $this->assertDatabaseCount('saas_transfers', 0);
});

test('local provisioning resumes failed owner initialization without replacing the registered shop', function (): void {
    Storage::fake('local');
    $this->seed(LocalDevelopmentSeeder::class);
    $owner = User::factory()->create();
    Event::fake([TenantCreated::class]);
    $reservation = Tenant::factory()->create(['user_id' => $owner->id]);
    $identity = [$reservation->id, $reservation->uuid, $reservation->user_id, $reservation->database()->getName()];
    $failOnce = true;
    Event::listen('eloquent.creating: '.ShopUser::class, function () use (&$failOnce): void {
        if ($failOnce) {
            $failOnce = false;
            throw new LogicException('Local owner initialization failed.');
        }
    });

    expect(fn () => app(TenantProvisioner::class)->provision($reservation))
        ->toThrow(LogicException::class, 'Local owner initialization failed.');
    expect(tenancy()->initialized)->toBeFalse();
    expect($reservation->fresh()->status)->toBe(StatusEnum::PROVISIONING_FAILED);
    expect($reservation->database()->manager()->databaseExists($identity[3]))->toBeTrue();
    $reservation->run(function (): void {
        $this->assertDatabaseCount('shop', 0, 'tenant');
        $this->assertDatabaseCount('users', 0, 'tenant');
    });

    app(TenantProvisioner::class)->provision($reservation->fresh());
    $restored = $reservation->fresh();
    expect([$restored->id, $restored->uuid, $restored->user_id, $restored->database()->getName()])->toBe($identity);
    expect($restored->status)->toBe(StatusEnum::PROVISIONING);
    expect($restored->provisioned_at)->not->toBeNull();
    expect($restored->schema_version)->not->toBeNull();
    $this->assertDatabaseCount('users', 2);
    $this->assertDatabaseCount('tenants', 1);
    $restored->run(function () use ($restored, $owner): void {
        $this->assertDatabaseCount('shop', 1, 'tenant');
        $this->assertDatabaseCount('users', 1, 'tenant');
        $profile = DB::connection('tenant')->table('shop')->sole();
        expect($profile->tenant_uuid)->toBe($restored->uuid);
        expect($profile->business_type)->toBe('OTHER');
        expect($profile->theme_code)->toBe('default');
        expect(json_decode($profile->colors, true, flags: JSON_THROW_ON_ERROR))->toEqual(['primary' => '#2563EB', 'secondary' => '#FFFFFF']);
        expect($profile->cart_lifetime_days)->toBe(7);
        expect(ShopUser::where('central_user_uuid', $owner->uuid)->count())->toBe(1);
    });
    expect(tenancy()->initialized)->toBeFalse();
});

test('local seeding is refused in production before inserting accounts', function (): void {
    $this->app['env'] = 'production';
    // Invoke the seeder itself, not Artisan's production confirmation prompt.
    app(LocalDevelopmentSeeder::class)->run();
    expect(User::withTrashed()->count())->toBe(0);
    expect(Tenant::withTrashed()->count())->toBe(0);
});

test('local seeding does not insert or elevate accounts in an existing central database', function (): void {
    $user = User::factory()->create(['email' => 'existing@example.test']);
    $original = $user->fresh()->getRawOriginal();
    $this->seed(LocalDevelopmentSeeder::class);
    expect(User::withTrashed()->count())->toBe(1);
    expect($user->fresh()->getRawOriginal())->toBe($original);
    expect($user->fresh()->roles()->count())->toBe(0);
    expect(User::withTrashed()->where('email', 'admin@example.test')->exists())->toBeFalse();

    // Even a colliding demo address must never acquire root privileges.
    $collision = User::factory()->create(['email' => 'admin@example.test']);
    $collisionOriginal = $collision->fresh()->getRawOriginal();
    $this->seed(LocalDevelopmentSeeder::class);
    expect(User::withTrashed()->count())->toBe(2);
    expect($collision->fresh()->getRawOriginal())->toBe($collisionOriginal);
    expect($collision->fresh()->roles()->count())->toBe(0);
    expect(Tenant::withTrashed()->count())->toBe(0);
});

test('the local administrator seeder uses real isolated MySQL constraints without duplicate accounts or roles', function (): void {
    // TestCase already creates a dedicated, guarded MySQL database per test class.
    expect(DB::connection()->getDriverName())->toBe('mysql');
    expect(DB::connection()->getDatabaseName())->toStartWith('aydra_test_');
    $this->seed(LocalDevelopmentSeeder::class);
    $admin = User::withTrashed()->sole();
    $root = Role::forCentralGuard()->where('is_super_admin', true)->sole();
    $this->seed(LocalDevelopmentSeeder::class);
    expect(User::withTrashed()->sole()->uuid)->toBe($admin->uuid);
    expect(Role::forCentralGuard()->where('is_super_admin', true)->sole()->uuid)->toBe($root->uuid);
    $this->assertDatabaseCount('model_has_roles', 1);
    expect($admin->fresh()->roles()->sole()->id)->toBe($root->id);
})->skip(fn (): bool => getenv('AYDRA_TEST_LOCAL_SEED_MYSQL') !== '1', 'Opt in to isolated fixture databases with AYDRA_TEST_LOCAL_SEED_MYSQL=1.');
