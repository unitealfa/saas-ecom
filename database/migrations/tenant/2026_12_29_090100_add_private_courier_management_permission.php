<?php

use App\Models\Central\Tenants\Tenant;
use App\Models\Shared\Authorization\PermissionAssignment;
use App\Models\Tenant\Permissions\Permission;
use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantPermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        abort_unless(tenancy()->initialized && tenancy()->tenant instanceof Tenant, 403);
        $db = DB::connection('tenant');
        $db->transaction(function () use ($db): void {
            $shop = $db->table('shop')->where('singleton', 1)->lockForUpdate()->first();
            $tenant = tenancy()->tenant;
            if ($shop !== null && ($shop->tenant_uuid !== $tenant->uuid || $tenant->owner === null)) {
                throw new LogicException('Contexte de boutique invalide.');
            }
            $codes = ['shop.delivery.providers.manage', 'shop.orders.delivery.assign', 'shop.orders.delivery.correct'];
            $permissions = collect($codes)->mapWithKeys(function (string $code): array {
                return [$code => Permission::firstOrCreate(['name' => $code, 'guard_name' => Permission::GUARD],
                    ['label' => TenantPermissionCatalog::ALL[$code]])];
            });
            if ($shop === null || $tenant->owner === null) {
                return;
            }
            $owner = User::where('central_user_uuid', $tenant->owner->uuid)->lockForUpdate()->first();
            if ($owner === null) {
                return;
            }
            foreach ($permissions as $code => $permission) {
                $identity = ['permission_id' => $permission->id, 'model_type' => $owner->getMorphClass(), 'model_id' => $owner->id];
                if ($db->table('model_has_permissions')->where($identity)->exists()
                    || $db->table('activity_log')->where('subject_type', $owner->getMorphClass())->where('subject_id', $owner->id)
                        ->where('event', 'tenant_member_permission_revoke')->where('properties->permission', $code)->exists()) {
                    continue;
                }
                $db->table('model_has_permissions')->insert([...$identity, 'assigned_at' => now(),
                    'expires_at' => now()->addDays(PermissionAssignment::NEVER_EXPIRES_DAYS)]);
            }
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        throw new LogicException('Le droit de gestion des livreurs doit être conservé.');
    }
};
