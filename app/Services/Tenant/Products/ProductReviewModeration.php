<?php

namespace App\Services\Tenant\Products;

use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class ProductReviewModeration
{
    public function change(User $actor, string $productUuid, string $reviewUuid, int $expectedStatus, string $expectedState, int $status): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $productUuid, $reviewUuid, $expectedStatus, $expectedState, $status): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('reviews', Product::class);
            $product = Product::where('uuid', $productUuid)->lockForUpdate()->firstOrFail();
            $review = DB::connection('tenant')->table('product_reviews')->where('product_id', $product->id)
                ->where('uuid', $reviewUuid)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_if($review === null, 404);
            if ((int) $review->moderation_status !== $expectedStatus || ! hash_equals(hash('sha256', json_encode($review, JSON_THROW_ON_ERROR)), $expectedState)) {
                throw ValidationException::withMessages(['review' => 'Cet avis a changé. Rechargez la page.']);
            }
            if (! in_array($status, [2, 3, 4], true) || $status === $expectedStatus) {
                throw ValidationException::withMessages(['review' => 'Cette action est indisponible.']);
            }
            DB::connection('tenant')->table('product_reviews')->where('id', $review->id)->update([
                'moderation_status' => $status, 'moderated_by_id' => $actor->id, 'moderated_at' => now(),
                'published_at' => $status === 2 ? now() : null, 'updated_at' => now()]);
            activity()->causedBy($actor)->performedOn($product)->event('product_review_moderated')
                ->withProperties(['review_uuid' => $reviewUuid, 'before' => $expectedStatus, 'after' => $status])->log('Avis produit modéré.');
        }, 3);
    }
}
