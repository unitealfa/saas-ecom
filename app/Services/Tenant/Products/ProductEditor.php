<?php

namespace App\Services\Tenant\Products;

use App\Enums\Tenant\Products\ProductTypeEnum;
use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class ProductEditor
{
    public function state(Product $product): string
    {
        return hash('sha256', json_encode($product->getRawOriginal(), JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, string $uuid, array $data): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $uuid, $data): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('update', Product::class);
            $product = Product::where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            if (! hash_equals($this->state($product), $data['expected_state'])) {
                throw ValidationException::withMessages(['expected_state' => 'Ce produit a été modifié. Rechargez la page.']);
            }
            $category = Category::withTrashed()->where('record_type', 1)->where('uuid', $data['category_uuid'])->lockForUpdate()->first();
            if ($category === null || ($category->trashed() && $category->id !== $product->category_id)) {
                throw ValidationException::withMessages(['category_uuid' => 'Cette catégorie est indisponible.']);
            }
            if (Product::withTrashed()->where('slug', $data['slug'])->whereKeyNot($product->id)->exists()) {
                throw ValidationException::withMessages(['slug' => 'Ce slug est déjà utilisé.']);
            }
            $values = ['name' => $data['name'], 'slug' => $data['slug'], 'category_id' => $category->id,
                'description' => $data['description'] ?? null, 'sale_unit' => $data['sale_unit']];
            foreach (['short_description', 'brand', 'customization_instructions'] as $field) {
                if (array_key_exists($field, $data)) {
                    $values[$field] = $data[$field];
                }
            }
            if (array_key_exists('allows_customization', $data)) {
                $values['allows_customization'] = (bool) $data['allows_customization'];
                $values['type'] = $values['allows_customization'] ? ProductTypeEnum::CUSTOMIZED : ProductTypeEnum::STANDARD;
            }
            $product->forceFill($values)->save();
            activity()->causedBy($actor)->performedOn($product)->event('product_updated')->log('Produit physique modifié.');
        }, 3);
    }
}
