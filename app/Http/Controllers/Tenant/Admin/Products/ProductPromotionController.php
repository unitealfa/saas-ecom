<?php

namespace App\Http\Controllers\Tenant\Admin\Products;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Products\StoreProductPromotionRequest;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductPromotion;
use App\Services\Tenant\Products\ProductPromotionManager;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class ProductPromotionController extends Controller
{
    public function index(Request $request, string $product): View
    {
        Gate::forUser($request->user('tenant'))->authorize('promotions', Product::class);
        $product = Product::where('uuid', $product)->firstOrFail();

        return view('tenant.pages.admin.products.promotions', ['product' => $product,
            'variants' => $product->variants()->where('is_active', true)->orderBy('label')->get(),
            'promotions' => ProductPromotion::where('product_id', $product->id)->orderBy('priority')->orderBy('id')->paginate(20)]);
    }

    public function store(StoreProductPromotionRequest $request, string $product, ProductPromotionManager $manager): RedirectResponse
    {
        $manager->create($request->user('tenant'), $product, $request->validated());

        return to_route('tenant.admin.products.promotions', $product)->with('status', 'Promotion créée.');
    }

    public function toggle(Request $request, string $product, string $promotion, ProductPromotionManager $manager): RedirectResponse
    {
        Gate::forUser($request->user('tenant'))->authorize('promotions', Product::class);
        $data = $request->validate(['expected_state' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D']]);
        $manager->toggle($request->user('tenant'), $product, $promotion, $data['expected_state']);

        return to_route('tenant.admin.products.promotions', $product)->with('status', 'Promotion mise à jour.');
    }
}
