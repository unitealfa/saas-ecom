<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $table = config('permission.table_names.roles');
        if (! is_string($table) || $table === '') {
            throw new LogicException('La table des profils de boutique est introuvable.');
        }

        $roleName = 'aydra_private_courier';
        $guard = 'tenant';
        $roles = DB::connection('tenant')->table($table);
        $existing = $roles->where('guard_name', $guard)->where('name', $roleName)->first();
        $signature = hash('sha256', '[]');

        if ($existing !== null) {
            if (! $existing->is_system || ! $existing->is_protected || $existing->permission_signature !== $signature) {
                throw new LogicException('Le nom réservé du profil système Livreur est déjà utilisé.');
            }

            return;
        }

        if (DB::connection('tenant')->table($table)->where('guard_name', $guard)
            ->where('permission_signature', $signature)->exists()) {
            throw new LogicException('La signature du profil système Livreur est déjà utilisée.');
        }

        DB::connection('tenant')->table($table)->insert([
            'uuid' => (string) Str::uuid(),
            'name' => $roleName,
            'guard_name' => $guard,
            'permission_signature' => $signature,
            'label' => 'Livreur',
            'is_system' => true,
            'is_protected' => true,
            'is_super_admin' => false,
            'permission_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Keep the profile when rolling back; invitations or members may already reference it.
    }
};
