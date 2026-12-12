<?php

namespace App\Services\Tenant\Storefront;

use App\Enums\MediaVisibilityEnum;
use App\Enums\Tenant\Products\PublicationStatusEnum;
use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Media\Media;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductVariant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

final class PublicCatalog
{
    /** @return list<array<string, mixed>> */
    public function navigation(): array
    {
        abort_unless(tenancy()->initialized, 403);
        $categories = Category::where('record_type', 1)->where('is_active', true)
            ->orderBy('position')->orderBy('id')->get(['id', 'uuid', 'parent_id', 'name', 'slug']);
        $groups = $categories->groupBy('parent_id');
        $build = function ($parent, array $visited = []) use (&$build, $groups): array {
            return $groups->get($parent, collect())->filter(fn ($category) => ! isset($visited[$category->id]))
                ->map(function ($category) use (&$build, $visited): array {
                    return ['uuid' => $category->uuid, 'name' => $category->name,
                        'url' => route('tenant.storefront.category', $category->slug, absolute: false),
                        'children' => $build($category->id, array_replace($visited, [$category->id => true]))];
                })->values()->all();
        };

        return array_values($build(null));
    }

    public function category(string $slug): Category
    {
        abort_unless(tenancy()->initialized, 403);

        return Category::where('record_type', 1)->where('is_active', true)->where('slug', $slug)->firstOrFail();
    }

    /** @return Builder<Product> */
    public function visibleProducts(): Builder
    {
        abort_unless(tenancy()->initialized, 403);

        return Product::where('status', PublicationStatusEnum::PUBLISHED->value)->whereNull('quota_disabled_at')
            ->whereHas('variants', fn (Builder $query) => $query->where('is_active', true))
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('categories')
                ->whereColumn('categories.id', 'products.category_id')->where('categories.record_type', 1)
                ->where('categories.is_active', true)->whereNull('categories.deleted_at'));
    }

    /** @return LengthAwarePaginator<int, array<string, mixed>> */
    public function products(Category $category, string $currency): LengthAwarePaginator
    {
        $active = fn (Builder $query) => $query->where('is_active', true);
        $products = $this->visibleProducts()->where('category_id', $category->id)
            ->select(['products.id', 'products.uuid', 'products.name'])
            ->withMin(['variants as minimum_price' => $active], 'sale_price')
            ->withMax(['variants as maximum_price' => $active], 'sale_price')
            ->orderBy('id')->paginate(24, ['id', 'uuid', 'name']);
        $ids = $products->getCollection()->pluck('id');
        $variants = ProductVariant::whereIn('product_id', $ids)->where('is_active', true)->pluck('product_id', 'id');
        $productType = (new Product)->getMorphClass();
        $variantType = (new ProductVariant)->getMorphClass();
        $media = Media::where('collection_name', 'gallery')->where('visibility', MediaVisibilityEnum::PUBLIC->value)
            ->where('disk', 'local')->whereIn('mime_type', ['image/jpeg', 'image/png', 'image/webp'])
            ->where(function ($query) use ($ids, $variants, $productType, $variantType): void {
                $query->where(fn ($q) => $q->where('model_type', $productType)->whereIn('model_id', $ids))
                    ->orWhere(fn ($q) => $q->where('model_type', $variantType)->whereIn('model_id', $variants->keys()));
            })->orderByDesc('is_primary')->orderBy('position')->orderBy('id')->get(['uuid', 'model_type', 'model_id', 'alt_text']);
        $images = [];
        foreach ($media as $image) {
            $productId = $image->model_type === $productType ? $image->model_id : $variants->get($image->model_id);
            if ($productId !== null && ! isset($images[$productId])) {
                $images[$productId] = ['url' => route('tenant.storefront.product-image', $image->uuid, absolute: false), 'alt' => $image->alt_text ?? ''];
            }
        }
        /** @var list<array<string, mixed>> $items */
        $items = [];
        foreach ($products->getCollection() as $product) {
            $minimum = $product->getAttribute('minimum_price');
            $maximum = $product->getAttribute('maximum_price');
            $items[] = [
                'name' => $product->name, 'price' => $minimum, 'currency' => $currency,
                'multiple_prices' => (string) $minimum !== (string) $maximum,
                'images' => isset($images[$product->id]) ? [$images[$product->id]] : [['url' => '/images/storefront/product-placeholder.svg', 'alt' => 'Image du produit indisponible']],
            ];
        }

        return new LengthAwarePaginator($items, $products->total(), $products->perPage(),
            $products->currentPage(), $products->getOptions());
    }
}
