<?php

namespace App\Models\Tenant\Products;

use App\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Stancl\Tenancy\Database\Concerns\TenantConnection;

/** @property string $sale_price */
class ProductVariant extends Model
{
    use HasPublicUuid, SoftDeletes, TenantConnection;

    public static function standardCombinationSignature(): string
    {
        return self::combinationSignature([]);
    }

    /** @param array<string, string> $optionValues Axis UUID => value UUID. */
    public static function combinationSignature(array $optionValues): string
    {
        $normalized = [];
        foreach ($optionValues as $axis => $value) {
            $axis = strtolower($axis);
            $value = strtolower($value);
            if (! Str::isUuid($axis) || ! Str::isUuid($value) || isset($normalized[$axis])) {
                throw new \InvalidArgumentException('Invalid option combination.');
            }
            $normalized[$axis] = $value;
        }
        ksort($normalized, SORT_STRING);
        $options = [];
        foreach ($normalized as $axis => $value) {
            $options[] = [$axis, $value];
        }

        return hash('sha256', json_encode(['version' => 1, 'options' => $options], JSON_THROW_ON_ERROR));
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
