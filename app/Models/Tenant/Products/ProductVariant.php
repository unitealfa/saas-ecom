<?php

namespace App\Models\Tenant\Products;

use App\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Stancl\Tenancy\Database\Concerns\TenantConnection;

class ProductVariant extends Model
{
    use HasPublicUuid, SoftDeletes, TenantConnection;

    public static function standardCombinationSignature(): string
    {
        return hash('sha256', '{"version":1,"options":[]}');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    protected function casts(): array
    {
        return [
            'sale_price' => 'decimal:2',
            'unit_cost' => 'decimal:2',
            'previous_price' => 'decimal:2',
            'is_active' => 'boolean',
            'used_at' => 'immutable_datetime',
            'tax_configuration' => 'array',
        ];
    }
}
