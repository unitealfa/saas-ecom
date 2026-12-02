<?php

namespace App\Policies\Tenant;

use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;
use App\Services\Tenant\Authorization\TenantAuthorizationMode;

final class TagPolicy
{
    public function create(User $actor): bool
    {
        return (TenantAccess::active($actor) && TenantAuthorizationMode::individualOnly() && TenantAccess::isOwner($actor))
            || TenantAccess::allows($actor, 'shop.tags.create');
    }

    public function update(User $actor): bool
    {
        return (TenantAccess::active($actor) && TenantAuthorizationMode::individualOnly() && TenantAccess::isOwner($actor))
            || TenantAccess::allows($actor, 'shop.tags.update');
    }
}
