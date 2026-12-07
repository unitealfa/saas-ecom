<?php

namespace App\Http\Controllers\Tenant\Admin\Products;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Products\StoreProductImageRequest;
use App\Models\Tenant\Media\Media;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductVariant;
use App\Services\Tenant\Products\ProductImageService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ProductImageController extends Controller
{
    public function index(Request $request, string $product): View
    {
        Gate::forUser($request->user('tenant'))->authorize('images', Product::class);
        $product = Product::where('uuid', $product)->firstOrFail();
        $variants = $product->variants()->orderBy('label')->get();
        $images = Media::where('collection_name', 'gallery')->where(function ($query) use ($product, $variants): void {
            $query->where(fn ($q) => $q->where('model_type', $product->getMorphClass())->where('model_id', $product->id))
                ->orWhere(fn ($q) => $q->where('model_type', (new ProductVariant)->getMorphClass())->whereIn('model_id', $variants->modelKeys()));
        })->orderBy('position')->get();

        return view('tenant.pages.admin.products.images', compact('product', 'variants', 'images'));
    }

    public function store(StoreProductImageRequest $request, string $product, ProductImageService $service): RedirectResponse
    {
        $service->add($request->user('tenant'), $product, $request->validated(), $request->file('image'));

        return to_route('tenant.admin.products.images', $product)->with('status', 'Image ajoutée.');
    }

    public function show(Request $request, string $product, string $media): StreamedResponse
    {
        Gate::forUser($request->user('tenant'))->authorize('images', Product::class);
        $product = Product::where('uuid', $product)->firstOrFail();
        $image = Media::where('uuid', $media)->where('collection_name', 'gallery')->firstOrFail();
        $belongs = ($image->model_type === $product->getMorphClass() && $image->model_id === $product->id)
            || ($image->model_type === (new ProductVariant)->getMorphClass() && $product->variants()->whereKey($image->model_id)->exists());
        abort_unless($belongs && $image->disk === 'local' && in_array($image->mime_type, ['image/jpeg', 'image/png', 'image/webp'], true)
            && Storage::disk('local')->exists($image->storage_key), 404);

        return Storage::disk('local')->response($image->storage_key, $image->original_name, [
            'Content-Type' => $image->mime_type, 'Content-Security-Policy' => "default-src 'none'",
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }
}
