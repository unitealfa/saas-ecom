<?php

namespace App\Models\Tenant\Products;

use App\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Stancl\Tenancy\Database\Concerns\TenantConnection;

/** @property string $value */
final class ProductPromotion extends Model
{
    use HasPublicUuid, SoftDeletes, TenantConnection;

    protected function casts(): array
    {
        return ['value' => 'decimal:2', 'is_active' => 'boolean', 'started_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime'];
    }
}
