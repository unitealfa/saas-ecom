<?php

namespace Database\Seeders\Central;

use App\Models\Central\Countries\Country;
use App\Models\Central\Roles\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use LogicException;

class LocalDevelopmentSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('Compte de démonstration ignoré hors environnement local ou testing.');

            return;
        }

        if (tenancy()->initialized) {
            throw new LogicException('Central context required.');
        }

        // DatabaseSeeder may run repeatedly on an already populated database.
        // Never add a known-password administrator or repair its role implicitly.
        if (User::withTrashed()->exists()) {
            return;
        }

        $created = DB::connection(config('tenancy.database.central_connection'))->transaction(function (): bool {
            // Serialize concurrent invocations of this initializer on the root row.
            $role = Role::forCentralGuard()->where('name', 'root')
                ->where('is_super_admin', true)->where('is_system', true)
                ->where('is_protected', true)->lockForUpdate()->firstOrFail();

            if (User::withTrashed()->exists()) {
                return false;
            }

            $user = User::unguarded(fn () => User::create([
                'first_name' => 'Admin',
                'last_name' => 'Essai',
                'email' => 'admin@example.test',
                'password' => Hash::make('LocalTest!2026-Owner'),
                'country_id' => Country::where('code', 'DZ')->firstOrFail()->id,
                'email_verified_at' => now(),
            ]));

            // Account and role assignment succeed or roll back together.
            $user->assignRole($role);

            return true;
        });

        if ($created) {
            $this->command?->info('Super Admin initialisé.');
        }
    }
}
