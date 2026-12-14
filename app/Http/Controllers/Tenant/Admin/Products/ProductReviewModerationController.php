<?php

namespace App\Http\Controllers\Tenant\Admin\Products;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Products\Product;
use App\Services\Tenant\Products\ProductReviewModeration;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class ProductReviewModerationController extends Controller
{
    public function index(Request $request, string $product): View
    {
        Gate::forUser($request->user('tenant'))->authorize('reviews', Product::class);
        $product = Product::where('uuid', $product)->firstOrFail();
        $reviews = DB::connection('tenant')->table('product_reviews')->where('product_id', $product->id)
            ->whereNull('deleted_at')->orderBy('moderation_status')->orderByDesc('created_at')->paginate(20);

        return view('tenant.pages.admin.products.reviews', compact('product', 'reviews'));
    }

    public function update(Request $request, string $product, string $review, ProductReviewModeration $moderation): RedirectResponse
    {
        Gate::forUser($request->user('tenant'))->authorize('reviews', Product::class);
        $data = $request->validate(['expected_status' => ['required', 'integer', 'in:1,2,3,4'], 'expected_state' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'], 'status' => ['required', 'integer', 'in:2,3,4']]);
        $moderation->change($request->user('tenant'), $product, $review, (int) $data['expected_status'], $data['expected_state'], (int) $data['status']);

        return to_route('tenant.admin.products.reviews', $product)->with('status', 'Avis modéré.');
    }
}
