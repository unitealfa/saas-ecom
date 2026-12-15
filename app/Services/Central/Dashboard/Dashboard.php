<?php

namespace App\Services\Central\Dashboard;

use App\Enums\Central\Deployments\StatusEnum as DeploymentStatus;
use App\Enums\Central\Tenants\StatusEnum;
use App\Models\Central\Deployments\TenantSchemaDeployment;
use App\Models\Central\Tenants\Tenant;
use App\Models\Central\Users\User;
use App\Services\Central\Authorization\CentralUserAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class Dashboard
{
    public function __construct(private CentralUserAccess $access) {}

    /**
     * @return array{shops: Collection<int, array{uuid: string, name: string, status: string, ready: bool, status_value: value-of<StatusEnum>, can_edit_profile: bool}>, staff: bool}
     */
    public function forUser(User $user): array
    {
        $staff = $this->access->isStaff($user);

        if ($staff) {
            return ['shops' => collect(), 'staff' => true];
        }

        /** @var \Illuminate\Database\Eloquent\Collection<int, Tenant> $shops */
        $shops = $user->tenants()->with('domains')->orderBy('id')->get();
        $pending = TenantSchemaDeployment::whereIn('tenant_id', $shops->modelKeys())
            ->whereIn('status', [DeploymentStatus::PENDING, DeploymentStatus::RUNNING])
            ->pluck('tenant_id')->map(fn ($id): int => (int) $id)->all();

        return ['shops' => $shops->map(function (Tenant $shop) use ($pending, $user): array {
            $running = in_array($shop->id, $pending, true);
            $domain = $shop->domains->firstWhere('is_primary', true);
            $preparing = $running || ($shop->status === StatusEnum::ACTIVE
                && ($shop->provisioned_at === null || blank($shop->schema_version)));
            $ready = $shop->status === StatusEnum::ACTIVE && $shop->provisioned_at !== null
                && filled($shop->schema_version) && ! $running && $domain?->isReadyAsPrimary();

            return ['uuid' => $shop->uuid, 'name' => $shop->shop_name,
                'status' => $preparing ? 'En préparation' : $shop->status->label(), 'ready' => (bool) $ready,
                'status_value' => $shop->status->value, 'can_edit_profile' => $ready && $this->canEditProfile($shop, $user)];
        }), 'staff' => false];
    }

    private function canEditProfile(Tenant $tenant, User $owner): bool
    {
        try {
            $db = DB::build($tenant->database()->connection());
            if (! $db->table('tenant_authorization_state')->where('id', 1)->where('individual_only', 1)->exists()
                || ! $db->table('shop')->where('singleton', 1)->where('tenant_uuid', $tenant->uuid)->exists()) {
                return false;
            }
            $local = $db->table('users')->where('central_user_uuid', $owner->uuid)->where('status', 1)
                ->where('membership_status', 1)->whereNotNull('joined_at')->whereNotNull('email_verified_at')
                ->whereNull('quota_disabled_at')->whereNull('deleted_at')->first(['id']);
            if ($local === null) {
                return false;
            }

            return $db->table('model_has_permissions as grants')->join('permissions', 'permissions.id', '=', 'grants.permission_id')
                ->where('grants.model_type', 'shop_user')->where('grants.model_id', $local->id)
                ->where('permissions.guard_name', 'tenant')->whereIn('permissions.name', ['shop.profile.view', 'shop.profile.update'])
                ->where('grants.assigned_at', '<=', now())->where('grants.expires_at', '>', now())
                ->distinct()->count('permissions.name') === 2;
        } catch (\Throwable) {
            return false;
        }
    }
}
