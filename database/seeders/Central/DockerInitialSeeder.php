<?php

namespace Database\Seeders\Central;

use App\Models\Central\Countries\Country;
use App\Models\Central\Roles\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use LogicException;

/** Explicit first installation only; never creates a known-password administrator. */
class DockerInitialSeeder extends Seeder
{
    public function run(): void
    {
        if (tenancy()->initialized || ! app()->environment('local') || ! in_array(config('tenancy.isolation_mode'), ['dev', 'stable'], true)) {
            throw new LogicException('Isolated local Docker context required.');
        }
        if (User::withTrashed()->exists()) {
            throw new LogicException('Initial administrator already exists. No data changed.');
        }
        if ($this->command === null) {
            throw new LogicException('Interactive initial administrator setup required.');
        }

        $email = $this->command->ask('Initial administrator email');
        $password = $this->command->secret('Initial administrator password (minimum 16 characters)');
        $confirmation = $this->command->secret('Confirm password');
        $validator = Validator::make(['email' => $email, 'password' => $password, 'password_confirmation' => $confirmation], [
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', 'min:16', 'max:72', 'confirmed'],
        ]);
        if ($validator->fails() || ! is_string($email) || ! is_string($password)) {
            throw new LogicException('Initial administrator credentials invalid.');
        }
        $this->call([
            CountrySeeder::class,
            ShippingCarrierSeeder::class,
            GeographicAreaSeeder::class,
            SamexGeoMappingSeeder::class,
            SamexShippingRateSeeder::class,
            TenantTeamQuotaFeatureSeeder::class,
            TenantShippingQuotaFeatureSeeder::class,
            DomainQuotaFeatureSeeder::class,
            CartLifetimeFeatureSeeder::class,
            ProductQuotaFeatureSeeder::class,
            FreePlanSeeder::class,
            AuthorizationSeeder::class,
        ]);
        DB::connection(config('tenancy.database.central_connection'))->transaction(function () use ($email, $password): void {
            $role = Role::forCentralGuard()->where('name', 'root')
                ->where('is_super_admin', true)->where('is_system', true)->where('is_protected', true)
                ->lockForUpdate()->firstOrFail();
            if (User::withTrashed()->exists()) {
                throw new LogicException('Initial administrator already exists.');
            }
            $user = User::unguarded(fn () => User::create([
                'first_name' => 'Admin',
                'last_name' => 'Aydra',
                'email' => $email,
                'password' => Hash::make($password),
                'country_id' => Country::where('code', 'DZ')->firstOrFail()->id,
                'email_verified_at' => now(),
            ]));
            $user->assignRole($role);
        });
        $this->command->info('Initial administrator created.');
    }
}
