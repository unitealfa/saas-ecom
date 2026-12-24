<?php

namespace App\Services\Tenant\Storefront;

use App\Enums\MediaVisibilityEnum;
use App\Enums\Tenant\Products\PublicationStatusEnum;
use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Media\Media;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductPromotion;
use App\Models\Tenant\Products\ProductVariant;
use App\Services\Tenant\Products\PromotionPrice;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PublicCatalog
{
    public function __construct(private readonly PromotionPrice $promotionPrice) {}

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

    /** @param list<int> $productIds
     *  @return array<int, string>
     */
    public function cartImages(array $productIds): array
    {
        abort_unless(tenancy()->initialized, 403);
        $images = [];
        $type = (new Product)->getMorphClass();
        $media = Media::where('collection_name', 'gallery')->where('visibility', MediaVisibilityEnum::PUBLIC->value)
            ->where('disk', 'local')->whereIn('mime_type', ['image/jpeg', 'image/png', 'image/webp'])
            ->where('model_type', $type)->whereIn('model_id', $productIds)->orderBy('position')->orderBy('id')->get();
        foreach ($media as $image) {
            $images[$image->model_id] ??= route('tenant.storefront.product-image', $image->uuid, absolute: false);
        }

        return $images;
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
        $products = $this->visibleProducts()->where('category_id', $category->id)
            ->select(['products.id', 'products.uuid', 'products.name'])
            ->orderBy('id')->paginate(24, ['id', 'uuid', 'name']);
        $ids = $products->getCollection()->pluck('id');
        $variantRows = ProductVariant::whereIn('product_id', $ids)->where('is_active', true)->get(['id', 'product_id', 'sale_price']);
        $variants = $variantRows->pluck('product_id', 'id');
        $promotions = ProductPromotion::whereIn('product_id', $ids)->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('started_at')->orWhere('started_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '>', now()))->get()->groupBy('product_id');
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
            $priced = $variantRows->where('product_id', $product->id)->map(function ($variant) use ($promotions): array {
                return ['base' => $variant->sale_price, ...$this->promotionPrice->calculate($variant->sale_price, $variant->id, 1, $promotions->get($variant->product_id, collect()))];
            })->sort(fn ($a, $b) => BigDecimal::of($a['price'])->compareTo($b['price']))->values();
            $minimum = $priced->first();
            $maximum = $priced->last();
            $selectedPromotion = $minimum['promotion'];
            $items[] = [
                'name' => $product->name, 'url' => route('tenant.storefront.product', $product->uuid, absolute: false),
                'price' => $minimum['price'], 'currency' => $currency,
                'reviews_url' => route('tenant.storefront.reviews', $product->uuid, absolute: false),
                'multiple_prices' => ! BigDecimal::of($minimum['price'])->isEqualTo($maximum['price']),
                'promotion' => $selectedPromotion !== null && BigDecimal::of($minimum['price'])->isLessThan($minimum['base']) ? [
                    'requires_code' => false, 'applied' => true, 'promotional_price' => $minimum['price'],
                    'old_price' => $minimum['base'], 'label' => $selectedPromotion->name,
                    'discount_percentage' => (int) $selectedPromotion->discount_type === 1 ? $selectedPromotion->value : null,
                    'discount_amount' => (string) BigDecimal::of($minimum['base'])->minus($minimum['price'])->toScale(2),
                ] : null,
                'images' => isset($images[$product->id]) ? [$images[$product->id]] : [['url' => '/images/storefront/product-placeholder.svg', 'alt' => 'Image du produit indisponible']],
            ];
        }

        return new LengthAwarePaginator($items, $products->total(), $products->perPage(),
            $products->currentPage(), $products->getOptions());
    }

    /** @return array<string, mixed> */
    public function product(string $uuid, string $currency, bool $includeStock = false): array
    {
        $product = $this->visibleProducts()->where('uuid', $uuid)
            ->firstOrFail(['products.id', 'products.uuid', 'products.name', 'products.brand', 'products.short_description', 'products.description', 'products.allows_customization', 'products.customization_instructions']);
        $variants = $product->variants()->where('is_active', true)->orderBy('position')->orderBy('id')
            ->get($includeStock ? ['id', 'uuid', 'label', 'sale_price', 'physical_stock', 'reserved_stock'] : ['id', 'uuid', 'label', 'sale_price']);
        $promotions = $this->activePromotions((int) $product->id);
        $db = DB::connection('tenant');
        $rows = $db->table('product_options')->where('product_id', $product->id)->whereNull('deleted_at')
            ->orderBy('position')->orderBy('id')->get(['id', 'uuid', 'parent_id', 'record_type', 'name', 'display_type', 'color_hex']);
        $axes = $rows->filter(fn ($row) => (int) $row->record_type === 1)->keyBy('id');
        $values = $rows->filter(fn ($row) => (int) $row->record_type === 2)->keyBy('id');
        $parts = $db->table('variant_option_values')->where('product_id', $product->id)
            ->whereIn('variant_id', $variants->modelKeys())->get(['variant_id', 'option_id', 'value_id'])->groupBy('variant_id');
        $variantData = [];
        $used = [];
        foreach ($variants as $variant) {
            $selection = [];
            foreach ($parts->get($variant->id, collect()) as $part) {
                $axis = $axes->get($part->option_id);
                $value = $values->get($part->value_id);
                abort_unless($axis !== null && $value !== null && (int) $value->parent_id === (int) $axis->id, 404);
                $selection[$axis->uuid] = $value->uuid;
                $used[$value->uuid] = true;
            }
            abort_unless(count($selection) === $axes->count(), 404);
            $calculated = $this->promotionPrice->calculate($variant->sale_price, $variant->id, 1, $promotions);
            $variantData[] = ['uuid' => $variant->uuid, 'label' => $variant->label, 'price' => $calculated['price'], 'base_price' => $variant->sale_price, 'option_values' => $selection, 'promotion' => $this->publicPromotion($calculated['promotion'], $variant->sale_price, $calculated['price'])];
            if ($includeStock) {
                $variantData[array_key_last($variantData)]['available_stock'] = max(0, (int) $variant->physical_stock - (int) $variant->reserved_stock);
            }
        }
        abort_if($variantData === [], 404);
        $options = [];
        foreach ($axes as $axis) {
            $axisValues = [];
            foreach ($values as $value) {
                if ((int) $value->parent_id !== (int) $axis->id || ! isset($used[$value->uuid])) {
                    continue;
                }
                $color = is_string($value->color_hex) && preg_match('/^#[0-9a-fA-F]{6}$/D', $value->color_hex) === 1 ? $value->color_hex : null;
                $axisValues[] = ['uuid' => $value->uuid, 'name' => $value->name, 'color' => $color];
            }
            $options[] = ['uuid' => $axis->uuid, 'name' => $axis->name, 'display_type' => (int) $axis->display_type, 'values' => $axisValues];
        }
        $variantType = (new ProductVariant)->getMorphClass();
        $variantUuids = $variants->pluck('uuid', 'id');
        $media = Media::where('collection_name', 'gallery')->where('visibility', MediaVisibilityEnum::PUBLIC->value)
            ->where('disk', 'local')->whereIn('mime_type', ['image/jpeg', 'image/png', 'image/webp'])
            ->where(function ($query) use ($product, $variants, $variantType): void {
                $query->where(fn ($q) => $q->where('model_type', (new Product)->getMorphClass())->where('model_id', $product->id))
                    ->orWhere(fn ($q) => $q->where('model_type', $variantType)->whereIn('model_id', $variants->modelKeys()));
            })->orderByDesc('is_primary')->orderBy('position')->orderBy('id')->get(['uuid', 'alt_text', 'model_type', 'model_id']);

        return [
            'name' => $product->name, 'brand' => $product->brand,
            'short_description' => $product->short_description, 'description' => $product->description,
            'allows_customization' => (bool) $product->allows_customization,
            'customization_instructions' => $product->allows_customization ? $product->customization_instructions : null,
            'currency' => $currency,
            'reviews_url' => route('tenant.storefront.reviews', $product->uuid, absolute: false),
            'quote_url' => route('tenant.storefront.product.quote', $product->uuid, absolute: false),
            'images' => $media->map(fn (Media $image): array => [
                'url' => route('tenant.storefront.product-image', $image->uuid, absolute: false), 'alt' => $image->alt_text ?? '',
                'variant_uuid' => $image->model_type === $variantType ? $variantUuids->get($image->model_id) : null,
            ])->all(),
            'options' => $options,
            'variants' => $variantData,
        ];
    }

    /** @return array{variant_uuid: string, quantity: int, price: string, base_price: string, subtotal: string, promotion: array{label: string, discount_percentage: ?string, discount_amount: string}|null, available_stock?: int} */
    public function quote(string $uuid, string $variantUuid, int $quantity, bool $includeStock = false): array
    {
        if ($quantity < 1 || $quantity > 2147483647) {
            throw ValidationException::withMessages(['quantity' => 'Quantité invalide.']);
        }
        $product = $this->visibleProducts()->where('uuid', $uuid)->firstOrFail(['products.id']);
        $variant = $product->variants()->where('uuid', $variantUuid)->where('is_active', true)->firstOrFail($includeStock ? ['id', 'uuid', 'sale_price', 'physical_stock', 'reserved_stock'] : ['id', 'uuid', 'sale_price']);
        $calculated = $this->promotionPrice->calculate($variant->sale_price, $variant->id, $quantity, $this->activePromotions((int) $product->id));

        return ['variant_uuid' => $variant->uuid, 'quantity' => $quantity, 'price' => $calculated['price'],
            'base_price' => $variant->sale_price, 'subtotal' => (string) BigDecimal::of($calculated['price'])->multipliedBy($quantity)->toScale(2),
            'promotion' => $this->publicPromotion($calculated['promotion'], $variant->sale_price, $calculated['price'])]
            + ($includeStock ? ['available_stock' => max(0, (int) $variant->physical_stock - (int) $variant->reserved_stock)] : []);
    }

    /** @return array{label: string, discount_percentage: ?string, discount_amount: string}|null */
    private function publicPromotion(?ProductPromotion $promotion, string $base, string $price): ?array
    {
        if ($promotion === null || ! BigDecimal::of($price)->isLessThan($base)) {
            return null;
        }

        return [
            'label' => $promotion->name,
            'discount_percentage' => (int) $promotion->discount_type === 1 ? $promotion->value : null,
            'discount_amount' => (string) BigDecimal::of($base)->minus($price)->toScale(2),
        ];
    }

    /** @return \Illuminate\Support\Collection<int, ProductPromotion> */
    private function activePromotions(int $productId): \Illuminate\Support\Collection
    {
        $now = now();

        return ProductPromotion::where('product_id', $productId)->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('started_at')->orWhere('started_at', '<=', $now))
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '>', $now))->get();
    }
}
