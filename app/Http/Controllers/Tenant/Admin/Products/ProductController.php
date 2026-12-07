<?php

namespace App\Http\Controllers\Tenant\Admin\Products;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Products\StoreProductRequest;
use App\Http\Requests\Tenant\Products\UpdateProductRequest;
use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Media\Media;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductVariant;
use App\Services\ReferenceCacheGeneration;
use App\Services\Tenant\Products\ProductCreator;
use App\Services\Tenant\Products\ProductEditor;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class ProductController extends Controller
{
    public function create(Request $request): View
    {
        Gate::forUser($request->user('tenant'))->authorize('create', Product::class);
        $read = fn (): array => Category::where('record_type', 1)->orderBy('name')->get(['uuid', 'name', 'slug'])->toArray();
        $categories = ReferenceCacheGeneration::catalog((new Category)->getConnection(), 'categories', 'parents:v2', $read, $read, tenant()->uuid);

        return view('tenant.pages.admin.products.create', compact('categories'));
    }

    public function store(StoreProductRequest $request, ProductCreator $creator): RedirectResponse
    {
        $product = $creator->create($request->user('tenant'), $request->validated());
        $message = $request->boolean('publish') ? 'Produit créé et publié.' : 'Produit créé en brouillon.';

        return Gate::forUser($request->user('tenant'))->allows('viewAny', Product::class)
            ? to_route('tenant.admin.products.edit', $product->uuid)->with('status', $message)
            : to_route('tenant.admin.products.create')->with('status', $message);
    }

    public function index(Request $request): View
    {
        Gate::forUser($request->user('tenant'))->authorize('viewAny', Product::class);
        $products = Product::orderByDesc('id')->paginate(20);

        return view('tenant.pages.admin.products.index', compact('products'));
    }

    public function edit(Request $request, string $product, ProductEditor $editor): View
    {
        Gate::forUser($request->user('tenant'))->authorize('viewAny', Product::class);
        $product = Product::where('uuid', $product)->firstOrFail();
        $categories = [];
        $currentCategory = null;
        if (Gate::forUser($request->user('tenant'))->allows('update', Product::class)) {
            $read = fn (): array => Category::where('record_type', 1)->orderBy('name')->get(['uuid', 'name', 'slug'])->toArray();
            $categories = ReferenceCacheGeneration::catalog((new Category)->getConnection(), 'categories', 'product-edit-categories:v1', $read, $read, tenant()->uuid);
            $currentCategory = Category::withTrashed()->where('record_type', 1)->whereKey($product->category_id)->first();
            if ($currentCategory?->trashed()) {
                $categories[] = $currentCategory->only(['uuid', 'name', 'slug']);
            }
        }
        $variants = collect();
        $images = collect();
        if (Gate::forUser($request->user('tenant'))->allows('images', Product::class)) {
            $variants = $product->variants()->orderBy('label')->get();
            $images = Media::where('collection_name', 'gallery')->where(function ($query) use ($product, $variants): void {
                $query->where(fn ($q) => $q->where('model_type', $product->getMorphClass())->where('model_id', $product->id))
                    ->orWhere(fn ($q) => $q->where('model_type', (new ProductVariant)->getMorphClass())->whereIn('model_id', $variants->modelKeys()));
            })->orderBy('position')->get();
        }

        return view('tenant.pages.admin.products.edit', ['product' => $product, 'categories' => $categories,
            'currentCategory' => $currentCategory, 'expectedState' => $editor->state($product), 'variants' => $variants, 'images' => $images]);
    }

    public function update(UpdateProductRequest $request, string $product, ProductEditor $editor): RedirectResponse
    {
        $editor->update($request->user('tenant'), $product, $request->validated());

        return to_route('tenant.admin.products.edit', $product)->with('status', 'Produit modifié.');
    }
}
