<?php

namespace App\Services\Tenant\Products;

use App\Enums\Tenant\Products\PublicationStatusEnum;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class ProductPublication
{
    public function __construct(private readonly ProductEditor $editor) {}

    /** @param array<string, mixed> $data */
    public function change(User $actor, string $uuid, array $data): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $uuid, $data): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('publish', Product::class);
            $product = Product::where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            if (! hash_equals($this->editor->state($product), $data['expected_state'])) {
                throw ValidationException::withMessages(['publication' => 'Le produit a changé. Rechargez la page.']);
            }
            $publish = $data['action'] === 'publish';
            if ($product->status !== ($publish ? PublicationStatusEnum::DRAFT : PublicationStatusEnum::PUBLISHED)) {
                throw ValidationException::withMessages(['publication' => 'Ce changement de publication est impossible.']);
            }
            if ($publish) {
                $variants = $product->variants()->where('is_active', true)->orderBy('uuid')->lockForUpdate()->get();
                if ($variants->isEmpty()) {
                    throw ValidationException::withMessages(['publication' => 'Ajoutez une variante active avant de publier.']);
                }
                $db = DB::connection('tenant');
                $axes = $db->table('product_options')->where('product_id', $product->id)->where('record_type', 1)->whereNull('deleted_at')->pluck('id')->sort()->values()->all();
                foreach ($variants as $variant) {
                    $parts = $db->table('variant_option_values as composition')->join('product_options as value', 'value.id', '=', 'composition.value_id')
                        ->where('composition.variant_id', $variant->id)->whereNull('value.deleted_at')->pluck('composition.option_id')->sort()->values()->all();
                    if ($parts !== $axes) {
                        throw ValidationException::withMessages(['publication' => 'Une variante active a une composition incomplète.']);
                    }
                }
            }
            $product->forceFill(['status' => $publish ? PublicationStatusEnum::PUBLISHED : PublicationStatusEnum::DRAFT,
                'published_at' => $publish ? now() : null])->save();
            activity()->causedBy($actor)->performedOn($product)->event($publish ? 'product_published' : 'product_unpublished')
                ->log($publish ? 'Produit publié.' : 'Produit retiré de la vente.');
        }, 3);
    }
}
