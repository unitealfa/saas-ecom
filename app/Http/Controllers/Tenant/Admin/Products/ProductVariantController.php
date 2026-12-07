<?php

namespace App\Http\Controllers\Tenant\Admin\Products;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Products\UpdateProductVariantRequest;
use App\Models\Tenant\Products\Product;
use App\Services\Tenant\Products\ProductVariantEditor;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class ProductVariantController extends Controller
{
    public function edit(Request $request, string $product, ProductVariantEditor $editor): View
    {
        Gate::forUser($request->user('tenant'))->authorize('variants', Product::class);
        $product = Product::where('uuid', $product)->firstOrFail();

        return view('tenant.pages.admin.products.variants', ['product' => $product,
            'variants' => $product->variants()->orderByDesc('is_active')->orderBy('label')->get(), 'editor' => $editor]);
    }

    public function update(UpdateProductVariantRequest $request, string $product, string $variant, ProductVariantEditor $editor): RedirectResponse
    {
        $editor->update($request->user('tenant'), $product, $variant, $request->validated());

        return to_route('tenant.admin.products.variants', $product)->with('status', 'Prix et coût enregistrés.');
    }
}
