<?php

namespace App\Services\Tenant\Orders;

use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;
use App\Services\Tenant\Authorization\TenantAuthorizationMode;

final class OrderReadAccess
{
    public static function allows(?User $actor): bool
    {
        return $actor !== null && TenantAccess::active($actor)
            && TenantAuthorizationMode::individualOnly()
            && (TenantAccess::isOwner($actor) || TenantAccess::allows($actor, 'shop.orders.view'));
    }
}
