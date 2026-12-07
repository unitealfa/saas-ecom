<?php

namespace App\Http\Controllers\Tenant\Admin\Products;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Products\StoreProductOptionRequest;
use App\Models\Tenant\Products\Product;
use App\Services\Tenant\Products\ProductOptions;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class ProductOptionController extends Controller
{
    public function edit(Request $request, string $product, ProductOptions $options): View
    {
        Gate::forUser($request->user('tenant'))->authorize('options', Product::class);
        $product = Product::where('uuid', $product)->firstOrFail();

        return view('tenant.pages.admin.products.options', ['product' => $product,
            'variants' => $product->variants()->where('is_active', true)->orderBy('uuid')->get(), 'expectedState' => $options->state($product),
            'axes' => DB::connection('tenant')->table('product_options')->where('product_id', $product->id)->where('record_type', 1)->whereNull('deleted_at')->orderBy('position')->get(),
            'valuesByAxis' => DB::connection('tenant')->table('product_options')->where('product_id', $product->id)->where('record_type', 2)->whereNull('deleted_at')->orderBy('position')->get()->groupBy('parent_id')]);
    }

    public function store(StoreProductOptionRequest $request, string $product, ProductOptions $options): RedirectResponse
    {
        Gate::forUser($request->user('tenant'))->authorize('options', Product::class);
        $options->add($request->user('tenant'), $product, $request->validated());

        return to_route('tenant.admin.products.options', $product)->with('status', 'Option et variantes créées.');
    }
}
