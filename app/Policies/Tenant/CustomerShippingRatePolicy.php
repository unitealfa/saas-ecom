<?php

namespace App\Policies\Tenant;

use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;

final class CustomerShippingRatePolicy
{
    public function viewAny(User $user): bool
    {
        return TenantAccess::allows($user, 'shop.delivery.rates.view');
    }

    public function update(User $user): bool
    {
        return TenantAccess::allows($user, 'shop.delivery.rates.update');
    }
}
