<?php

namespace App\Services\Tenant\Products;

use App\Models\Tenant\Products\ProductPromotion;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

final class PromotionPrice
{
    /**
     * @param  Collection<int, ProductPromotion>  $promotions
     * @return array{price: string, promotion: ?ProductPromotion}
     */
    public function calculate(string $basePrice, int $variantId, int $quantity, Collection $promotions): array
    {
        $base = BigDecimal::of($basePrice);
        $eligible = [];
        foreach ($promotions as $promotion) {
            if (($promotion->variant_id !== null && (int) $promotion->variant_id !== $variantId)
                || (int) $promotion->minimum_quantity > $quantity || $promotion->sales_page_id !== null) {
                continue;
            }
            $value = BigDecimal::of($promotion->value);
            $price = match ((int) $promotion->discount_type) {
                1 => $base->multipliedBy(BigDecimal::of(100)->minus($value))->dividedBy(100, 2, RoundingMode::HalfUp),
                2 => $base->minus($value),
                3 => $value,
                default => null,
            };
            if ($price === null || $price->isGreaterThan($base)) {
                continue;
            }
            if ($price->isNegative()) {
                $price = BigDecimal::zero();
            }
            $eligible[] = ['price' => $price->toScale(2), 'promotion' => $promotion];
        }
        usort($eligible, fn ($a, $b) => ((int) $a['promotion']->priority <=> (int) $b['promotion']->priority)
            ?: $a['price']->compareTo($b['price']) ?: strcmp($a['promotion']->uuid, $b['promotion']->uuid));

        return ['price' => (string) ($eligible[0]['price'] ?? $base->toScale(2)), 'promotion' => $eligible[0]['promotion'] ?? null];
    }
}
