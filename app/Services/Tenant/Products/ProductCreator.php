<?php

namespace App\Services\Tenant\Products;

use App\Models\Central\Features\Feature;
use App\Enums\Tenant\Products\ProductTypeEnum;
use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductVariant;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantQuotaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class ProductCreator
{
    public function __construct(private readonly TenantQuotaService $quotas) {}

    public function create(User $actor, array $data): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $data): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('create', Product::class);
            $limit = $this->quotas->limit(Feature::PRODUCTS_CODE);
            if ($limit !== null && Product::quotaCounted()->count() >= $limit) {
                throw ValidationException::withMessages(['quota' => 'La limite de produits de votre offre est atteinte.']);
            }
            $category = Category::where('record_type', 1)->where('uuid', $data['category_uuid'])->lockForUpdate()->first();
            if ($category === null) {
                throw ValidationException::withMessages(['category_uuid' => 'Cette catégorie est indisponible.']);
            }
            if (Product::withTrashed()->where('slug', $data['slug'])->exists()) {
                throw ValidationException::withMessages(['slug' => 'Cette adresse est déjà utilisée.']);
            }
            if (ProductVariant::withTrashed()->where('sku', $data['sku'])->exists()) {
                throw ValidationException::withMessages(['sku' => 'Cette référence est déjà utilisée.']);
            }
            $product = new Product;
            $product->forceFill(['category_id' => $category->id, 'name' => $data['name'], 'slug' => $data['slug'],
                'description' => $data['description'] ?? null,
                'type' => ! empty($data['allows_customization']) ? ProductTypeEnum::CUSTOMIZED : ProductTypeEnum::STANDARD,
                'allows_customization' => (bool) ($data['allows_customization'] ?? false),
                'customization_instructions' => $data['customization_instructions'] ?? null,
                'sale_unit' => $data['sale_unit'], 'status' => 1, 'is_featured' => false, 'indexable' => false])->save();
            $variant = new ProductVariant;
            $variant->forceFill(['product_id' => $product->id, 'label' => 'Standard', 'sku' => $data['sku'],
                'combination_signature' => ProductVariant::standardCombinationSignature(), 'sale_price' => $data['sale_price'],
                'unit_cost' => $data['unit_cost'], 'physical_stock' => 0, 'reserved_stock' => 0, 'quarantine_stock' => 0,
                'low_stock_threshold' => 0, 'is_active' => true, 'position' => 0])->save();
            activity()->causedBy($actor)->performedOn($product)->event('product_created')->log('Produit physique créé.');
        }, 3);
    }
}
