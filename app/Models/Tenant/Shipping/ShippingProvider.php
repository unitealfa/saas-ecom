<?php

namespace App\Models\Tenant\Shipping;

use App\Concerns\HasPublicUuid;
use App\Enums\Tenant\Shipping\ShippingProviderTypeEnum;
use App\Models\Tenant\Users\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Stancl\Tenancy\Database\Concerns\TenantConnection;

#[Fillable(['user_id', 'type', 'name', 'phone', 'email', 'is_active'])]
final class ShippingProvider extends Model
{
    use HasPublicUuid, SoftDeletes, TenantConnection;

    protected function casts(): array
    {
        return ['type' => ShippingProviderTypeEnum::class, 'is_active' => 'boolean',
            'quota_disabled_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
