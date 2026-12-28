<?php

namespace App\Services\Tenant\Orders;

use App\Models\Tenant\Orders\Order;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductVariant;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class OrderVariantChange
{
    public function __construct(private readonly OrderStockReservation $stock) {}

    public function change(User $actor, string $orderUuid, int $expectedVersion, string $revisionUuid,
        string $itemUuid, string $variantUuid): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $orderUuid, $expectedVersion, $revisionUuid, $itemUuid, $variantUuid): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('updateVariant', Order::class);

            $db = DB::connection('tenant');
            $order = $db->table('orders')->where('uuid', $orderUuid)->lockForUpdate()->first();
            abort_if($order === null, 404);
            if ($order->cancelled_at !== null || (int) $order->commercial_status !== 1
                || $order->confirmed_revision_id !== null || $order->current_revision_id === null
                || (int) $order->lock_version !== $expectedVersion) {
                throw ValidationException::withMessages(['order' => 'La commande a changé ou ne peut plus être modifiée. Actualisez la page.']);
            }
            $revision = $db->table('order_revisions')->where('uuid', $revisionUuid)
                ->where('order_id', $order->id)->lockForUpdate()->first();
            if ($revision === null || (int) $revision->id !== (int) $order->current_revision_id) {
                throw ValidationException::withMessages(['order' => 'La version de commande a changé. Actualisez la page.']);
            }
            if ($db->table('shipments')->where('order_id', $order->id)->where('status', '>=', 3)->lockForUpdate()->first(['id']) !== null) {
                throw ValidationException::withMessages(['order' => 'La variante ne peut plus être modifiée après la remise du colis au transporteur.']);
            }

            $itemReference = $db->table('order_items')->where('revision_id', $revision->id)->where('uuid', $itemUuid)->first();
            if ($itemReference === null) {
                throw ValidationException::withMessages(['item' => 'Cet article ne fait pas partie de la version courante.']);
            }
            $targetReference = ProductVariant::withTrashed()->where('uuid', $variantUuid)->first(['id', 'product_id']);
            if ($targetReference === null || (int) $targetReference->product_id !== (int) $itemReference->product_id) {
                throw ValidationException::withMessages(['variant_uuid' => 'Choisissez une variante du même produit.']);
            }
            $itemReferences = $db->table('order_items')->where('revision_id', $revision->id)->orderBy('id')->get();
            $productIds = $itemReferences->pluck('product_id')->push($targetReference->product_id)->unique()->values();
            $products = Product::withTrashed()->whereIn('id', $productIds)->orderBy('uuid')->lockForUpdate()->get();
            if ($products->count() !== $productIds->count()) {
                throw ValidationException::withMessages(['order' => 'Un produit de la commande n’est plus disponible.']);
            }
            $variantIds = $itemReferences->pluck('variant_id')->push($targetReference->id)->unique()->values();
            $variants = ProductVariant::withTrashed()->whereIn('id', $variantIds)
                ->orderBy('uuid')->lockForUpdate()->get()->keyBy('id');
            $currentItems = $db->table('order_items')->where('revision_id', $revision->id)->orderBy('id')->lockForUpdate()->get();
            $item = $currentItems->firstWhere('uuid', $itemUuid);
            if ($item === null || (int) $item->reservation_status !== 1
                || (int) $item->variant_id !== (int) $itemReference->variant_id) {
                throw ValidationException::withMessages(['item' => 'Cet article ou sa réservation a changé. Rechargez la page.']);
            }
            if ((int) $targetReference->id === (int) $item->variant_id) {
                return;
            }
            $target = $variants->get($targetReference->id);
            if ($target === null || (int) $target->product_id !== (int) $item->product_id) {
                throw ValidationException::withMessages(['variant_uuid' => 'La variante sélectionnée a changé. Rechargez la page.']);
            }
            $options = $db->table('variant_option_values as v')
                ->join('product_options as axis', 'axis.id', '=', 'v.option_id')
                ->join('product_options as value', 'value.id', '=', 'v.value_id')
                ->where('v.variant_id', $target->id)->whereNull('axis.deleted_at')->whereNull('value.deleted_at')
                ->orderBy('axis.position')->orderBy('axis.id')
                ->get(['axis.uuid as option_uuid', 'axis.name as option', 'value.uuid as value_uuid', 'value.name as value']);
            $axisCount = $db->table('product_options')->where('product_id', $item->product_id)
                ->where('record_type', 1)->whereNull('deleted_at')->count();
            if ($options->count() !== $axisCount) {
                throw ValidationException::withMessages(['variant_uuid' => 'Les options de cette variante ne sont pas complètes.']);
            }

            $this->stock->release((int) $order->id, (int) $revision->id, (int) $actor->id);
            $now = now();
            $nextRevisionId = $db->table('order_revisions')->insertGetId([
                'uuid' => (string) Str::uuid(), 'order_id' => $order->id, 'author_id' => $actor->id,
                'free_shipping_rule_id' => $revision->free_shipping_rule_id, 'pickup_point_uuid' => $revision->pickup_point_uuid,
                'carrier_uuid' => $revision->carrier_uuid, 'carrier_snapshot' => $revision->carrier_snapshot,
                'province_uuid' => $revision->province_uuid, 'municipality_uuid' => $revision->municipality_uuid,
                'revision_number' => (int) $revision->revision_number + 1, 'currency' => $revision->currency,
                'country_code' => $revision->country_code, 'legal_seller_snapshot' => $revision->legal_seller_snapshot,
                'shipping_tax_snapshot' => $revision->shipping_tax_snapshot, 'reason' => 'Variante d’un article modifiée par la boutique.',
                'recipient_last_name' => $revision->recipient_last_name, 'recipient_first_name' => $revision->recipient_first_name,
                'phone' => $revision->phone, 'secondary_phone' => $revision->secondary_phone, 'email' => $revision->email,
                'address' => $revision->address, 'province_name' => $revision->province_name,
                'municipality_name' => $revision->municipality_name, 'postal_code' => $revision->postal_code,
                'delivery_mode' => $revision->delivery_mode, 'pickup_point_snapshot' => $revision->pickup_point_snapshot,
                'catalog_subtotal' => $revision->catalog_subtotal, 'applied_subtotal' => $revision->applied_subtotal,
                'customer_shipping_fee' => $revision->customer_shipping_fee, 'shipping_discount' => $revision->shipping_discount,
                'shipping_charge_bearer' => $revision->shipping_charge_bearer,
                'merchant_shipping_amount' => $revision->merchant_shipping_amount, 'order_total' => $revision->order_total,
                'return_cost_recovery_amount' => $revision->return_cost_recovery_amount,
                'return_cost_recovery_reason' => $revision->return_cost_recovery_reason,
                'amount_to_collect' => $revision->amount_to_collect, 'customer_note' => $revision->customer_note,
                'sales_terms_version' => $revision->sales_terms_version, 'sales_terms_snapshot' => $revision->sales_terms_snapshot,
                'created_at' => $now,
            ]);

            $nextItemUuid = null;
            foreach ($currentItems as $currentItem) {
                $isChanged = (int) $currentItem->id === (int) $item->id;
                $newItemUuid = (string) Str::uuid();
                if ($isChanged) {
                    $nextItemUuid = $newItemUuid;
                }
                $db->table('order_items')->insert([
                    'uuid' => $newItemUuid, 'revision_id' => $nextRevisionId,
                    'variant_id' => $isChanged ? $target->id : $currentItem->variant_id,
                    'product_id' => $currentItem->product_id, 'promotion_id' => $currentItem->promotion_id,
                    'sales_page_id' => $currentItem->sales_page_id, 'product_name' => $currentItem->product_name,
                    'variant_name' => $isChanged ? $target->label : $currentItem->variant_name,
                    'sku' => $isChanged ? $target->sku : $currentItem->sku,
                    'options_snapshot' => $isChanged ? json_encode($options->all(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : $currentItem->options_snapshot,
                    'customization_text' => $currentItem->customization_text, 'quantity' => $currentItem->quantity,
                    'catalog_unit_price' => $currentItem->catalog_unit_price, 'applied_unit_price' => $currentItem->applied_unit_price,
                    'is_price_overridden' => $currentItem->is_price_overridden, 'price_change_reason' => $currentItem->price_change_reason,
                    'price_origin' => $currentItem->price_origin, 'promotion_snapshot' => $currentItem->promotion_snapshot,
                    'unit_cost_snapshot' => $currentItem->unit_cost_snapshot, 'line_total' => $currentItem->line_total,
                    'tax_snapshot' => $currentItem->tax_snapshot, 'created_at' => $now,
                ]);
            }

            $db->table('orders')->where('id', $order->id)->update([
                'current_revision_id' => $nextRevisionId, 'lock_version' => $expectedVersion + 1, 'updated_at' => $now,
            ]);
            $this->stock->reserve((int) $order->id, $nextRevisionId, (int) $actor->id);
            $change = ['item_uuid' => $itemUuid, 'from_variant_uuid' => $variants->get($item->variant_id)->uuid,
                'to_variant_uuid' => $target->uuid];
            $db->table('order_history')->insert([
                'uuid' => (string) Str::uuid(), 'order_id' => $order->id, 'previous_revision_id' => $revision->id,
                'next_revision_id' => $nextRevisionId, 'actor_id' => $actor->id, 'action' => 'variant_changed',
                'previous_status' => (int) $order->commercial_status, 'new_status' => (int) $order->commercial_status,
                'changes' => json_encode($change, JSON_THROW_ON_ERROR),
                'note' => 'Variante modifiée de « '.$variants->get($item->variant_id)->label.' » vers « '.$target->label.' ».',
                'correlation_id' => (string) Str::uuid(), 'origin' => 1, 'created_at' => $now,
            ]);
            activity()->causedBy($actor)->performedOn(Order::query()->findOrFail($order->id))
                ->event('order.variant_changed')->withProperties([
                    'order_uuid' => $orderUuid, 'revision_uuid' => $revisionUuid, 'next_revision_id' => $nextRevisionId,
                    'item_uuid' => $itemUuid, 'from_variant_uuid' => $change['from_variant_uuid'], 'to_variant_uuid' => $target->uuid,
                    'new_item_uuid' => $nextItemUuid,
                ])->log('Variante d’article modifiée avant expédition.');
        }, 3);
    }
}
