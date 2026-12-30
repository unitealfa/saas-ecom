<?php

namespace App\Models\Tenant\Roles;

use App\Concerns\HasPublicUuid;
use App\Concerns\HasRoleMetadata;
use App\Concerns\LogsSafeActivity;
use App\Models\Tenant\Permissions\Permission;
use App\Services\Tenant\Authorization\TenantAuthorizationMode;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Spatie\Permission\Models\Role as PackageRole;
use Stancl\Tenancy\Database\Concerns\TenantConnection;

/**
 * @property bool $is_system
 * @property bool $is_protected
 * @property bool $is_super_admin
 * @property int $permission_version
 * @property string $label
 * @property string $permission_signature
 * @property string|null $quota_disabled_at
 */
#[Fillable(['name', 'label'])]
class Role extends PackageRole
{
    use HasPublicUuid, LogsSafeActivity, TenantConnection;

    public const string DEFAULT_COURIER_ROLE_NAME = 'aydra_private_courier';

    /** @use HasRoleMetadata<Permission> */
    use HasRoleMetadata;

    public const string GUARD = 'tenant';

    protected string $guard_name = self::GUARD;

    protected $attributes = [
        'guard_name' => self::GUARD,
        'is_system' => false,
        'is_protected' => false,
        'is_super_admin' => false,
        'permission_version' => 1,
    ];

    public function usesIndividualPermissions(): bool
    {
        return TenantAuthorizationMode::individualOnly();
    }

    protected function casts(): array
    {
        return [
            ...parent::casts(),
            'is_system' => 'boolean',
            'is_protected' => 'boolean',
            'is_super_admin' => 'boolean',
            'permission_version' => 'integer',
        ];
    }
}
