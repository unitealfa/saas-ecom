<?php

namespace App\Http\Controllers\Tenant\Admin\Products;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Products\StoreProductRequest;
use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Products\Product;
use App\Services\ReferenceCacheGeneration;
use App\Services\Tenant\Products\ProductCreator;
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
        $creator->create($request->user('tenant'), $request->validated());

        return to_route('tenant.admin.products.create')->with('status', 'Produit créé en brouillon.');
    }
}
