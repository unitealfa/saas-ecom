<?php

namespace App\Policies\Tenant;

use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;

final class ShippingProviderPolicy
{
    public function manage(User $user): bool
    {
        return TenantAccess::allows($user, 'shop.delivery.providers.manage');
    }

    public function assign(User $user): bool
    {
        return TenantAccess::allows($user, 'shop.orders.delivery.assign');
    }
}
