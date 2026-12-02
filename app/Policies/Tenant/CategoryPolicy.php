<?php

namespace App\Policies\Tenant;

use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;
use App\Services\Tenant\Authorization\TenantAuthorizationMode;

final class CategoryPolicy
{
    public function viewAny(User $actor): bool
    {
        return (TenantAccess::active($actor) && TenantAuthorizationMode::individualOnly() && TenantAccess::isOwner($actor))
            || TenantAccess::allows($actor, 'shop.categories.view')
            || TenantAccess::allows($actor, 'shop.categories.create')
            || TenantAccess::allows($actor, 'shop.categories.update');
    }

    public function create(User $actor): bool
    {
        return (TenantAccess::active($actor) && TenantAuthorizationMode::individualOnly() && TenantAccess::isOwner($actor))
            || TenantAccess::allows($actor, 'shop.categories.create');
    }

    public function update(User $actor): bool
    {
        return (TenantAccess::active($actor) && TenantAuthorizationMode::individualOnly() && TenantAccess::isOwner($actor))
            || TenantAccess::allows($actor, 'shop.categories.update');
    }
}
