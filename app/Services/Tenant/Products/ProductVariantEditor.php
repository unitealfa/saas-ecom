<?php

namespace App\Services\Tenant\Products;

use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductVariant;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class ProductVariantEditor
{
    public function state(ProductVariant $variant): string
    {
        return hash('sha256', json_encode($variant->getRawOriginal(), JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, string $productUuid, string $variantUuid, array $data): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $productUuid, $variantUuid, $data): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('variants', Product::class);
            $product = Product::where('uuid', $productUuid)->lockForUpdate()->firstOrFail();
            $variant = $product->variants()->where('uuid', $variantUuid)->lockForUpdate()->firstOrFail();
            if (! hash_equals($this->state($variant), $data['expected_state'])) {
                throw ValidationException::withMessages(['expected_state' => 'Cette variante a changé. Rechargez la page.']);
            }
            if (! $data['is_active'] && $variant->is_active
                && ! $product->variants()->where('is_active', true)->where('id', '<>', $variant->id)->exists()) {
                throw ValidationException::withMessages(['is_active' => 'Conservez au moins une variante active pour le produit.']);
            }
            $sku = trim($data['sku'] ?? $variant->sku);
            if ($sku === '') {
                throw ValidationException::withMessages(['sku' => 'La référence SKU est obligatoire.']);
            }
            if ($sku !== $variant->sku && $variant->used_at !== null) {
                throw ValidationException::withMessages(['sku' => 'La référence SKU d’une variante déjà utilisée ne peut pas être modifiée.']);
            }
            if ($sku !== $variant->sku && ProductVariant::withTrashed()->where('sku', $sku)->where('id', '<>', $variant->id)->exists()) {
                throw ValidationException::withMessages(['sku' => 'Cette référence SKU est déjà utilisée.']);
            }
            $variant->forceFill(['sku' => $sku, 'sale_price' => $data['sale_price'], 'unit_cost' => $data['unit_cost'], 'is_active' => $data['is_active']])->save();
            activity()->causedBy($actor)->performedOn($variant)->event('product_variant_updated')
                ->log('Référence SKU, prix, coût ou disponibilité de la variante modifiés.');
        }, 3);
    }
}
