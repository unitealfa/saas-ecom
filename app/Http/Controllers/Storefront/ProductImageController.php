<?php

namespace App\Http\Controllers\Storefront;

use App\Enums\MediaVisibilityEnum;
use App\Http\Controllers\Controller;
use App\Models\Tenant\Media\Media;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductVariant;
use App\Models\Tenant\Shop\Shop;
use App\Services\Tenant\Storefront\PublicCatalog;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ProductImageController extends Controller
{
    public function __invoke(string $media, PublicCatalog $catalog): StreamedResponse
    {
        abort_unless(tenancy()->initialized && tenant() !== null, 403);
        $shop = Shop::where('singleton', 1)->sole();
        abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
        $image = Media::where('uuid', $media)->where('collection_name', 'gallery')
            ->where('visibility', MediaVisibilityEnum::PUBLIC->value)->where('disk', 'local')->firstOrFail();
        $productId = match ($image->model_type) {
            (new Product)->getMorphClass() => $image->model_id,
            (new ProductVariant)->getMorphClass() => ProductVariant::whereKey($image->model_id)
                ->where('is_active', true)->value('product_id'),
            default => null,
        };
        abort_unless($productId !== null && $catalog->visibleProducts()->whereKey($productId)->exists()
            && in_array($image->mime_type, ['image/jpeg', 'image/png', 'image/webp'], true)
            && preg_match('~^shops/'.preg_quote((string) tenant()->uuid, '~').'/products/[a-f0-9-]{36}\.(?:jpg|png|webp)$~D', $image->storage_key) === 1, 404);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($image->storage_key), 404);
        $path = $disk->path($image->storage_key);
        $hash = hash_file('sha256', $path);
        abort_unless(is_string($hash) && is_string($image->file_hash) && hash_equals($image->file_hash, $hash)
            && (new \finfo(FILEINFO_MIME_TYPE))->file($path) === $image->mime_type, 404);

        return $disk->response($image->storage_key, null, ['Content-Type' => $image->mime_type,
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'", 'Cache-Control' => 'no-store']);
    }
}
