<?php

namespace App\Models\Tenant\Products;

use App\Concerns\HasPublicUuid;
use App\Enums\Tenant\Products\ProductTypeEnum;
use App\Enums\Tenant\Products\PublicationStatusEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Stancl\Tenancy\Database\Concerns\TenantConnection;

/**
 * @property ProductTypeEnum $type
 * @property PublicationStatusEnum $status
 */
class Product extends Model
{
    use HasPublicUuid, SoftDeletes, TenantConnection;

    /** @param Builder<static> $query */
    public function scopeQuotaCounted(Builder $query): void
    {
        $query->whereNull('quota_disabled_at')
            ->where('status', '!=', PublicationStatusEnum::ARCHIVED->value);
    }

    protected function casts(): array
    {
        return [
            'type' => ProductTypeEnum::class,
            'status' => PublicationStatusEnum::class,
            'allows_customization' => 'boolean',
            'is_featured' => 'boolean',
            'indexable' => 'boolean',
            'published_at' => 'immutable_datetime',
            'quota_disabled_at' => 'immutable_datetime',
            'benefits' => 'array',
            'faq' => 'array',
            'content_quantity' => 'decimal:3',
        ];
    }

    /** @return HasMany<ProductVariant, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }
}
