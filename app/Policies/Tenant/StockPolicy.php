<?php

namespace App\Policies\Tenant;

use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;
use App\Services\Tenant\Authorization\TenantAuthorizationMode;

final class StockPolicy
{
    public function viewAny(User $actor): bool
    {
        return $this->owner($actor) || TenantAccess::allows($actor, 'shop.stock.view') || TenantAccess::allows($actor, 'shop.stock.record') || TenantAccess::allows($actor, 'shop.stock.adjust') || TenantAccess::allows($actor, 'shop.stock.transform');
    }

    public function record(User $actor): bool
    {
        return $this->owner($actor) || TenantAccess::allows($actor, 'shop.stock.record');
    }

    public function adjust(User $actor): bool
    {
        return $this->owner($actor) || TenantAccess::allows($actor, 'shop.stock.adjust');
    }

    public function transform(User $actor): bool
    {
        return $this->owner($actor) || TenantAccess::allows($actor, 'shop.stock.transform');
    }

    private function owner(User $actor): bool
    {
        return TenantAccess::active($actor) && TenantAuthorizationMode::individualOnly() && TenantAccess::isOwner($actor);
    }
}
