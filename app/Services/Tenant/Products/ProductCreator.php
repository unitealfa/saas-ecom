<?php

namespace App\Services\Tenant\Products;

use App\Enums\Tenant\Products\ProductTypeEnum;
use App\Models\Central\Features\Feature;
use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductVariant;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantQuotaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ProductCreator
{
    public function __construct(private readonly TenantQuotaService $quotas, private readonly ProductImageService $images,
        private readonly ProductPublication $publication, private readonly ProductEditor $editor) {}

    /** @param array<string, mixed> $data */
    public function create(User $actor, array $data): Product
    {
        abort_unless(tenancy()->initialized, 403);
        $written = [];
        $committed = false;
        try {
            return DB::connection('tenant')->transaction(function () use ($actor, $data, &$written, &$committed): Product {
                foreach ($written as $path) {
                    Storage::disk('local')->delete($path);
                }
                $written = [];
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
                    throw ValidationException::withMessages(['slug' => 'Ce slug est déjà utilisé.']);
                }
                if (ProductVariant::withTrashed()->where('sku', $data['sku'])->exists()) {
                    throw ValidationException::withMessages(['sku' => 'Cette référence est déjà utilisée.']);
                }
                $product = new Product;
                $product->forceFill(['category_id' => $category->id, 'name' => $data['name'], 'slug' => $data['slug'],
                    'brand' => $data['brand'] ?? null, 'short_description' => $data['short_description'] ?? null,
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

                foreach ($data['images'] ?? [] as $index => $file) {
                    $written[] = $this->images->add($actor, $product->uuid, ['alt_text' => $data['image_alt'][$index] ?? null,
                        'is_primary' => $index === (int) ($data['primary_image'] ?? 0)], $file);
                }
                if (! empty($data['publish'])) {
                    // Compare the same persisted representation that publication reloads under lock.
                    $product->refresh();
                    $this->publication->change($actor, $product->uuid, ['action' => 'publish', 'expected_state' => $this->editor->state($product)]);
                }
                DB::connection('tenant')->afterCommit(function () use (&$committed): void {
                    $committed = true;
                });

                return $product;
            }, 3);
        } catch (Throwable $exception) {
            if (! $committed) {
                foreach ($written as $path) {
                    Storage::disk('local')->delete($path);
                }
            }
            throw $exception;
        }
    }
}
