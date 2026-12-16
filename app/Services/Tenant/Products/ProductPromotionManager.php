<?php

namespace App\Services\Tenant\Products;

use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductPromotion;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class ProductPromotionManager
{
    public function create(User $actor, string $uuid, array $data): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $uuid, $data): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('promotions', Product::class);
            $product = Product::where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            $variant = empty($data['variant_uuid']) ? null : $product->variants()->where('uuid', $data['variant_uuid'])->where('is_active', true)->lockForUpdate()->first();
            if (! empty($data['variant_uuid']) && $variant === null) {
                throw ValidationException::withMessages(['variant_uuid' => 'Cette variante est indisponible.']);
            }
            if ((int) $data['discount_type'] === 1 && BigDecimal::of($data['value'])->isGreaterThan(100)) {
                throw ValidationException::withMessages(['value' => 'Le pourcentage ne peut pas dépasser 100.']);
            }
            $promotion = new ProductPromotion;
            $promotion->forceFill(['product_id' => $product->id, 'variant_id' => $variant?->id, 'sales_page_id' => null,
                'name' => $data['name'], 'discount_type' => (int) $data['discount_type'], 'value' => $data['value'],
                'minimum_quantity' => $data['minimum_quantity'], 'priority' => $data['priority'],
                'started_at' => PromotionSchedule::utc($data['started_at'] ?? null, 'started_at'), 'ended_at' => PromotionSchedule::utc($data['ended_at'] ?? null, 'ended_at'), 'is_active' => true])->save();
            activity()->causedBy($actor)->performedOn($product)->event('product_promotion_created')->withProperties(['promotion_uuid' => $promotion->uuid])->log('Promotion créée.');
        }, 3);
    }

    public function toggle(User $actor, string $productUuid, string $promotionUuid, string $expected): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $productUuid, $promotionUuid, $expected): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('promotions', Product::class);
            $product = Product::where('uuid', $productUuid)->lockForUpdate()->firstOrFail();
            $promotion = ProductPromotion::where('product_id', $product->id)->where('uuid', $promotionUuid)->lockForUpdate()->firstOrFail();
            if (! hash_equals(hash('sha256', json_encode($promotion->getRawOriginal(), JSON_THROW_ON_ERROR)), $expected)) {
                throw ValidationException::withMessages(['promotion' => 'Cette promotion a changé. Rechargez la page.']);
            }
            $promotion->forceFill(['is_active' => ! $promotion->is_active])->save();
            activity()->causedBy($actor)->performedOn($product)->event('product_promotion_status_changed')->withProperties(['promotion_uuid' => $promotion->uuid, 'active' => $promotion->is_active])->log('État de la promotion modifié.');
        }, 3);
    }
}
