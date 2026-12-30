<?php

namespace App\Policies\Tenant;

use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;

final class OrderPolicy
{
    public function viewAny(User $user): bool
    {
        return TenantAccess::allows($user, 'shop.orders.view');
    }

    public function cancel(User $user): bool
    {
        return TenantAccess::allows($user, 'shop.orders.cancel');
    }

    public function confirm(User $user): bool
    {
        return TenantAccess::allows($user, 'shop.orders.confirm');
    }

    public function updateVariant(User $user): bool
    {
        return TenantAccess::allows($user, 'shop.orders.variants.update');
    }

    public function replaceProduct(User $user): bool
    {
        return TenantAccess::allows($user, 'shop.orders.products.replace');
    }

    public function updateQuantity(User $user): bool
    {
        return TenantAccess::allows($user, 'shop.orders.items.quantity.update');
    }

    public function updatePrice(User $user): bool
    {
        return TenantAccess::allows($user, 'shop.orders.items.price.update');
    }

    public function assignDelivery(User $user): bool
    {
        return TenantAccess::allows($user, 'shop.orders.delivery.assign');
    }

    public function correctDelivery(User $user): bool
    {
        return TenantAccess::allows($user, 'shop.orders.delivery.correct');
    }
}
