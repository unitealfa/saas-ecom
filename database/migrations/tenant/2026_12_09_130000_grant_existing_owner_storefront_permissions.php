<?php

use App\Enums\Tenant\Users\MembershipStatusEnum;
use App\Enums\Tenant\Users\StatusEnum;
use App\Models\Central\Tenants\Tenant;
use App\Models\Shared\Authorization\PermissionAssignment;
use App\Models\Tenant\Permissions\Permission;
use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantPermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection('tenant');
        if (! Schema::connection('tenant')->hasColumn('tenant_authorization_state', 'storefront_owner_upgraded')) {
            Schema::connection('tenant')->table('tenant_authorization_state', function (Blueprint $table): void {
                $table->boolean('storefront_owner_upgraded')->default(false);
            });
        }
        $db->transaction(function () use ($db): void {
            $state = $db->table('tenant_authorization_state')->where('id', 1)->lockForUpdate()->first();
            if ($state === null) {
                throw new LogicException('État des autorisations indisponible.');
            }
            if ($state->storefront_owner_upgraded) {
                return;
            }
            $shop = $db->table('shop')->where('singleton', 1)->lockForUpdate()->first();
            if ($shop === null) {
                $db->table('tenant_authorization_state')->where('id', 1)->update(['storefront_owner_upgraded' => true]);

                return;
            }
            $tenant = tenancy()->tenant;
            if (! tenancy()->initialized || ! $tenant instanceof Tenant || $tenant->owner === null || $shop->tenant_uuid !== $tenant->uuid) {
                throw new LogicException('Contexte de boutique invalide.');
            }
            $owner = User::where('central_user_uuid', $tenant->owner->uuid)->lockForUpdate()->first();
            if ($owner === null || $owner->status !== StatusEnum::ACTIVE || $owner->membership_status !== MembershipStatusEnum::ACTIVE) {
                $db->table('tenant_authorization_state')->where('id', 1)->update(['storefront_owner_upgraded' => true]);

                return;
            }
            foreach (TenantPermissionCatalog::ALL as $code => $label) {
                if (! str_starts_with($code, 'shop.storefront.')) {
                    continue;
                }
                $permission = Permission::firstOrCreate(['name' => $code, 'guard_name' => Permission::GUARD], ['label' => $label]);
                $identity = ['permission_id' => $permission->id, 'model_type' => $owner->getMorphClass(), 'model_id' => $owner->id];
                if ($db->table('model_has_permissions')->where($identity)->exists()) {
                    continue;
                }
                if ($db->table('activity_log')->where('subject_type', $owner->getMorphClass())->where('subject_id', $owner->id)
                    ->where('event', 'tenant_member_permission_revoke')->where('properties->permission', $code)->exists()) {
                    continue;
                }
                $db->table('model_has_permissions')->insert([...$identity,
                    'assigned_at' => now(), 'expires_at' => now()->addDays(PermissionAssignment::NEVER_EXPIRES_DAYS),
                ]);
            }
            $db->table('tenant_authorization_state')->where('id', 1)->update(['storefront_owner_upgraded' => true]);
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        throw new LogicException('La mise à niveau des droits ne peut pas être rejouée automatiquement.');
    }
};
