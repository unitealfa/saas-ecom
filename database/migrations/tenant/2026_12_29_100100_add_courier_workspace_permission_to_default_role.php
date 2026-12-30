<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $tables = config('permission.table_names');
        foreach (['permissions', 'roles', 'role_has_permissions'] as $key) {
            if (! is_string($tables[$key] ?? null) || $tables[$key] === '') {
                throw new LogicException('Les tables d’autorisations de la boutique sont indisponibles.');
            }
        }

        $db = DB::connection('tenant');
        $permission = $db->table($tables['permissions'])->where('guard_name', 'tenant')
            ->where('name', 'shop.courier.workspace')->first();
        if ($permission === null) {
            $db->table($tables['permissions'])->insert([
                'uuid' => (string) Str::uuid(), 'name' => 'shop.courier.workspace', 'guard_name' => 'tenant',
                'label' => 'Accéder à son espace livreur et gérer ses colis attribués', 'feature_code' => null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $permission = $db->table($tables['permissions'])->where('guard_name', 'tenant')
                ->where('name', 'shop.courier.workspace')->first();
        }

        $role = $db->table($tables['roles'])->where('guard_name', 'tenant')
            ->where('name', 'aydra_private_courier')->first();
        if ($role === null || ! $role->is_system || ! $role->is_protected || $role->is_super_admin) {
            throw new LogicException('Le profil système Livreur est absent ou incompatible.');
        }

        $grants = $db->table($tables['role_has_permissions'])->where('role_id', $role->id)->get();
        $expectedSignature = hash('sha256', json_encode([[(int) $permission->id, 9999]], JSON_THROW_ON_ERROR));
        if ($grants->isEmpty()) {
            if ($role->permission_signature !== hash('sha256', '[]')) {
                throw new LogicException('La composition du profil système Livreur est incohérente.');
            }
            if ($db->table($tables['roles'])->where('guard_name', 'tenant')
                ->where('permission_signature', $expectedSignature)->where('id', '<>', $role->id)->exists()) {
                throw new LogicException('La permission du profil système Livreur entre en conflit avec un autre profil.');
            }

            $db->table($tables['role_has_permissions'])->insert([
                'permission_id' => $permission->id, 'role_id' => $role->id, 'duration_days' => 9999,
            ]);
            $db->table($tables['roles'])->where('id', $role->id)->update([
                'permission_signature' => $expectedSignature,
                'permission_version' => ((int) $role->permission_version) + 1,
                'updated_at' => now(),
            ]);

            return;
        }

        if ($grants->count() !== 1 || (int) $grants->first()->permission_id !== (int) $permission->id
            || (int) $grants->first()->duration_days !== 9999 || $role->permission_signature !== $expectedSignature) {
            throw new LogicException('La composition du profil système Livreur est incohérente.');
        }
    }

    public function down(): void
    {
        // Keep the permission and role because invitations or members may reference them.
    }
};
