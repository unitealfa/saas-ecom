<?php

namespace App\Policies\Tenant;

use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;
use App\Services\Tenant\Authorization\TenantAuthorizationMode;

final class ProductPolicy
{
    public function viewAny(User $actor): bool
    {
        return $this->update($actor) || $this->options($actor) || $this->variants($actor) || $this->images($actor) || $this->publish($actor) || $this->promotions($actor) || $this->reviews($actor);
    }

    public function create(User $actor): bool
    {
        return (TenantAccess::active($actor) && TenantAuthorizationMode::individualOnly() && TenantAccess::isOwner($actor))
            || TenantAccess::allows($actor, 'shop.products.create');
    }

    public function update(User $actor): bool
    {
        return (TenantAccess::active($actor) && TenantAuthorizationMode::individualOnly() && TenantAccess::isOwner($actor))
            || TenantAccess::allows($actor, 'shop.products.update');
    }

    public function options(User $actor): bool
    {
        return (TenantAccess::active($actor) && TenantAuthorizationMode::individualOnly() && TenantAccess::isOwner($actor))
            || TenantAccess::allows($actor, 'shop.products.options.update');
    }

    public function variants(User $actor): bool
    {
        return (TenantAccess::active($actor) && TenantAuthorizationMode::individualOnly() && TenantAccess::isOwner($actor))
            || TenantAccess::allows($actor, 'shop.products.variants.update');
    }

    public function images(User $actor): bool
    {
        return (TenantAccess::active($actor) && TenantAuthorizationMode::individualOnly() && TenantAccess::isOwner($actor))
            || TenantAccess::allows($actor, 'shop.products.images.update');
    }

    public function publish(User $actor): bool
    {
        return (TenantAccess::active($actor) && TenantAuthorizationMode::individualOnly() && TenantAccess::isOwner($actor))
            || TenantAccess::allows($actor, 'shop.products.publish');
    }

    public function promotions(User $actor): bool
    {
        return (TenantAccess::active($actor) && TenantAuthorizationMode::individualOnly() && TenantAccess::isOwner($actor))
            || TenantAccess::allows($actor, 'shop.products.promotions.update');
    }

    public function reviews(User $actor): bool
    {
        return (TenantAccess::active($actor) && TenantAuthorizationMode::individualOnly() && TenantAccess::isOwner($actor))
            || TenantAccess::allows($actor, 'shop.products.reviews.moderate');
    }
}
