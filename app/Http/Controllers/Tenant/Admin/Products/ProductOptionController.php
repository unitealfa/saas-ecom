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
        $axes = DB::connection('tenant')->table('product_options')->where('product_id', $product->id)
            ->where('record_type', 1)->whereNull('deleted_at')->orderBy('position')->orderBy('id')->get();
        $extensionBases = $axes->mapWithKeys(fn (object $axis): array => [(string) $axis->uuid => $options->extensionBases($product, (string) $axis->uuid)]);
        $variants = $product->variants()->where('is_active', true)->orderBy('uuid')->get();
        $emptyRows = $variants->mapWithKeys(fn ($variant): array => [$variant->uuid => ['sku' => '', 'price' => '', 'cost' => '', 'is_active' => true]])->all();

        return view('tenant.pages.admin.products.options', ['product' => $product,
            'variants' => $variants, 'emptyRows' => $emptyRows, 'expectedState' => $options->state($product),
            'axes' => $axes,
            'valuesByAxis' => DB::connection('tenant')->table('product_options')->where('product_id', $product->id)->where('record_type', 2)->whereNull('deleted_at')->orderBy('position')->orderBy('id')->get()->groupBy('parent_id'),
            'extensionBases' => $extensionBases]);
    }

    public function store(StoreProductOptionRequest $request, string $product, ProductOptions $options): RedirectResponse
    {
        Gate::forUser($request->user('tenant'))->authorize('options', Product::class);
        $options->add($request->user('tenant'), $product, $request->validated());

        return to_route('tenant.admin.products.options', $product)->with('status', 'Option et variantes créées.');
    }

    public function update(StoreProductOptionRequest $request, string $product, ProductOptions $options): RedirectResponse
    {
        $options->update($request->user('tenant'), $product, $request->validated());

        return to_route('tenant.admin.products.options', $product)->with('status', 'Option et valeurs mises à jour.');
    }
}
