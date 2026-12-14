<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Requests\Storefront\StoreProductReviewRequest;
use App\Services\Tenant\Storefront\PublicCatalog;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ProductReviewController extends Controller
{
    public function index(string $product, PublicCatalog $catalog): View
    {
        $product = $catalog->visibleProducts()->where('uuid', $product)->firstOrFail();
        $query = DB::connection('tenant')->table('product_reviews')->where('product_id', $product->id)
            ->where('moderation_status', 2)->whereNotNull('published_at')->whereNull('deleted_at');
        $summary = (clone $query)->selectRaw('COUNT(*) as review_count, AVG(note) as average_note')->first();
        $reviews = $query->orderByDesc('published_at')->orderByDesc('id')->paginate(10);

        return view('storefront.reviews.index', compact('product', 'reviews', 'summary'));
    }

    public function store(StoreProductReviewRequest $request, string $product, PublicCatalog $catalog): RedirectResponse
    {
        DB::connection('tenant')->transaction(function () use ($request, $product, $catalog): void {
            $item = $catalog->visibleProducts()->where('uuid', $product)->lockForUpdate()->firstOrFail();
            $data = $request->validated();
            DB::connection('tenant')->table('product_reviews')->insert(['uuid' => (string) Str::uuid(), 'product_id' => $item->id,
                'display_name' => $data['display_name'], 'note' => $data['note'], 'comment' => $data['comment'],
                'moderation_status' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }, 3);

        return to_route('tenant.storefront.reviews', $product)->with('status', 'Votre avis a été envoyé pour modération.');
    }
}
