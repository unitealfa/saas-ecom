<?php

namespace App\Services\Tenant\Orders;

use App\Models\Tenant\Orders\Order;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductVariant;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use Brick\Math\BigDecimal;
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
        $this->updateItem($actor, $orderUuid, $expectedVersion, $revisionUuid, $itemUuid, 'variant', $variantUuid);
    }

    public function replaceProduct(User $actor, string $orderUuid, int $expectedVersion, string $revisionUuid,
        string $itemUuid, string $variantUuid): void
    {
        $this->updateItem($actor, $orderUuid, $expectedVersion, $revisionUuid, $itemUuid, 'product', $variantUuid);
    }

    public function changeQuantity(User $actor, string $orderUuid, int $expectedVersion, string $revisionUuid,
        string $itemUuid, int $quantity): void
    {
        if ($quantity < 1 || $quantity > 2147483647) {
            throw ValidationException::withMessages(['quantity' => 'La quantité doit être comprise entre 1 et 2 147 483 647.']);
        }

        $this->updateItem($actor, $orderUuid, $expectedVersion, $revisionUuid, $itemUuid, 'quantity', null, $quantity);
    }

    public function changePrice(User $actor, string $orderUuid, int $expectedVersion, string $revisionUuid,
        string $itemUuid, string $unitPrice, string $reason): void
    {
        $reason = trim($reason);
        if (! preg_match('/^\d{1,6}(?:\.\d{1,2})?$/D', $unitPrice) || $reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['unit_price' => 'Saisissez un prix entre 0,00 et 999 999,99 DA et un motif de 500 caractères maximum.']);
        }
        $price = BigDecimal::of($unitPrice)->toScale(2);

        $this->updateItem($actor, $orderUuid, $expectedVersion, $revisionUuid, $itemUuid, 'price', null, null,
            (string) $price, $reason);
    }

    private function updateItem(User $actor, string $orderUuid, int $expectedVersion, string $revisionUuid,
        string $itemUuid, string $changeType, ?string $variantUuid = null, ?int $quantity = null,
        ?string $unitPrice = null, ?string $reason = null): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $orderUuid, $expectedVersion, $revisionUuid, $itemUuid,
            $changeType, $variantUuid, $quantity, $unitPrice, $reason): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize(match ($changeType) {
                'variant' => 'updateVariant',
                'product' => 'replaceProduct',
                'quantity' => 'updateQuantity',
                'price' => 'updatePrice',
                default => throw new LogicException('Modification de commande inconnue.'),
            }, Order::class);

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
            if ($db->table('shipments')->where('order_id', $order->id)->whereIn('status', [3, 4, 5, 6, 7, 9, 10, 11])
                ->lockForUpdate()->first(['id']) !== null) {
                throw ValidationException::withMessages(['order' => 'La variante ne peut plus être modifiée après la remise du colis au transporteur.']);
            }

            $itemReference = $db->table('order_items')->where('revision_id', $revision->id)->where('uuid', $itemUuid)->first();
            if ($itemReference === null) {
                throw ValidationException::withMessages(['item' => 'Cet article ne fait pas partie de la version courante.']);
            }
            $targetReference = $variantUuid === null
                ? ProductVariant::withTrashed()->whereKey($itemReference->variant_id)->first(['id', 'product_id'])
                : ProductVariant::withTrashed()->where('uuid', $variantUuid)->first(['id', 'product_id']);
            $replaceProduct = $changeType === 'product';
            if ($targetReference === null || ($replaceProduct && (int) $targetReference->product_id === (int) $itemReference->product_id)
                || ($changeType === 'variant' && (int) $targetReference->product_id !== (int) $itemReference->product_id)) {
                throw ValidationException::withMessages(['variant_uuid' => $replaceProduct
                    ? 'Choisissez une variante d’un autre produit.' : 'Choisissez une variante valide pour cet article.']);
            }
            $itemReferences = $db->table('order_items')->where('revision_id', $revision->id)->orderBy('id')->get();
            $productIds = $itemReferences->pluck('product_id')->push($targetReference->product_id)->unique()->values();
            $products = Product::withTrashed()->whereIn('id', $productIds)->orderBy('uuid')->lockForUpdate()->get()->keyBy('id');
            if ($products->count() !== $productIds->count()) {
                throw ValidationException::withMessages(['order' => 'Un produit de la commande n’est plus disponible.']);
            }
            $variantIds = $itemReferences->pluck('variant_id')->push($targetReference->id)->unique()->values();
            $variants = ProductVariant::withTrashed()->whereIn('id', $variantIds)
                ->orderBy('uuid')->lockForUpdate()->get()->keyBy('id');
            $targetProduct = $products->get($targetReference->product_id);
            $currentItems = $db->table('order_items')->where('revision_id', $revision->id)->orderBy('id')->lockForUpdate()->get();
            $item = $currentItems->firstWhere('uuid', $itemUuid);
            if ($item === null || (int) $item->reservation_status !== 1
                || (int) $item->variant_id !== (int) $itemReference->variant_id) {
                throw ValidationException::withMessages(['item' => 'Cet article ou sa réservation a changé. Rechargez la page.']);
            }
            $isUnchanged = match ($changeType) {
                'quantity' => $quantity === (int) $item->quantity,
                'price' => (bool) $item->is_price_overridden && (string) $item->applied_unit_price === $unitPrice
                    && $item->price_change_reason === $reason,
                default => (int) $targetReference->id === (int) $item->variant_id,
            };
            if ($isUnchanged) {
                return;
            }
            $target = $variants->get($targetReference->id);
            if ($target === null || $targetProduct === null || (int) $target->product_id !== (int) $targetProduct->id
                || ($changeType === 'variant' && (int) $target->product_id !== (int) $item->product_id)
                || ($replaceProduct && (int) $target->product_id === (int) $item->product_id)) {
                throw ValidationException::withMessages(['variant_uuid' => 'La variante sélectionnée a changé. Rechargez la page.']);
            }
            $options = collect();
            if (in_array($changeType, ['variant', 'product'], true)) {
                $options = $db->table('variant_option_values as v')
                    ->join('product_options as axis', 'axis.id', '=', 'v.option_id')
                    ->join('product_options as value', 'value.id', '=', 'v.value_id')
                    ->where('v.variant_id', $target->id)->whereNull('axis.deleted_at')->whereNull('value.deleted_at')
                    ->orderBy('axis.position')->orderBy('axis.id')
                    ->get(['axis.uuid as option_uuid', 'axis.name as option', 'value.uuid as value_uuid', 'value.name as value']);
                $axisCount = $db->table('product_options')->where('product_id', $target->product_id)
                    ->where('record_type', 1)->whereNull('deleted_at')->count();
                if ($options->count() !== $axisCount) {
                    throw ValidationException::withMessages(['variant_uuid' => 'Les options de cette variante ne sont pas complètes.']);
                }
            }

            $nextRevisionAmounts = [
                'catalog_subtotal' => $revision->catalog_subtotal,
                'applied_subtotal' => $revision->applied_subtotal,
                'order_total' => $revision->order_total,
                'amount_to_collect' => $revision->amount_to_collect,
            ];
            if ($changeType === 'quantity') {
                $totals = $db->table('order_items')
                    ->where('revision_id', $revision->id)
                    ->selectRaw(
                        'SUM(ROUND(catalog_unit_price * CASE WHEN id = ? THEN ? ELSE quantity END, 2)) AS catalog_subtotal, '
                        .'SUM(ROUND(applied_unit_price * CASE WHEN id = ? THEN ? ELSE quantity END, 2)) AS applied_subtotal',
                        [(int) $item->id, $quantity, (int) $item->id, $quantity],
                    )->first();
                $nextRevisionAmounts['catalog_subtotal'] = $totals->catalog_subtotal;
                $nextRevisionAmounts['applied_subtotal'] = $totals->applied_subtotal;
                if ($revision->order_total !== null) {
                    $nextTotal = number_format((float) $totals->applied_subtotal + (float) $revision->customer_shipping_fee
                        - (float) $revision->shipping_discount + (float) $revision->return_cost_recovery_amount, 2, '.', '');
                    $nextRevisionAmounts['order_total'] = $nextTotal;
                    $nextRevisionAmounts['amount_to_collect'] = $nextTotal;
                }
            } elseif ($changeType === 'price') {
                $totals = $db->table('order_items')->where('revision_id', $revision->id)
                    ->selectRaw(
                        'SUM(ROUND(catalog_unit_price * quantity, 2)) AS catalog_subtotal, '
                        .'SUM(ROUND(CASE WHEN id = ? THEN ? ELSE applied_unit_price END * quantity, 2)) AS applied_subtotal',
                        [(int) $item->id, $unitPrice],
                    )->first();
                $nextRevisionAmounts['catalog_subtotal'] = $totals->catalog_subtotal;
                $nextRevisionAmounts['applied_subtotal'] = $totals->applied_subtotal;
                if ($revision->order_total !== null) {
                    $nextTotal = number_format((float) $totals->applied_subtotal + (float) $revision->customer_shipping_fee
                        - (float) $revision->shipping_discount + (float) $revision->return_cost_recovery_amount, 2, '.', '');
                    $nextRevisionAmounts['order_total'] = $nextTotal;
                    $nextRevisionAmounts['amount_to_collect'] = $nextTotal;
                }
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
                'shipping_tax_snapshot' => $revision->shipping_tax_snapshot,
                'reason' => match ($changeType) {
                    'product' => 'Produit d’un article remplacé par la boutique.',
                    'quantity' => 'Quantité d’un article modifiée par la boutique.',
                    'price' => 'Prix négocié d’un article modifié par la boutique.',
                    default => 'Variante d’un article modifiée par la boutique.',
                },
                'recipient_last_name' => $revision->recipient_last_name, 'recipient_first_name' => $revision->recipient_first_name,
                'phone' => $revision->phone, 'secondary_phone' => $revision->secondary_phone, 'email' => $revision->email,
                'address' => $revision->address, 'province_name' => $revision->province_name,
                'municipality_name' => $revision->municipality_name, 'postal_code' => $revision->postal_code,
                'delivery_mode' => $revision->delivery_mode, 'pickup_point_snapshot' => $revision->pickup_point_snapshot,
                'catalog_subtotal' => $nextRevisionAmounts['catalog_subtotal'], 'applied_subtotal' => $nextRevisionAmounts['applied_subtotal'],
                'customer_shipping_fee' => $revision->customer_shipping_fee, 'shipping_discount' => $revision->shipping_discount,
                'shipping_charge_bearer' => $revision->shipping_charge_bearer,
                'merchant_shipping_amount' => $revision->merchant_shipping_amount, 'order_total' => $nextRevisionAmounts['order_total'],
                'return_cost_recovery_amount' => $revision->return_cost_recovery_amount,
                'return_cost_recovery_reason' => $revision->return_cost_recovery_reason,
                'amount_to_collect' => $nextRevisionAmounts['amount_to_collect'], 'customer_note' => $revision->customer_note,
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
                    'product_id' => $isChanged && $replaceProduct ? $targetProduct->id : $currentItem->product_id,
                    'promotion_id' => $isChanged && $changeType === 'price' ? null : $currentItem->promotion_id,
                    'sales_page_id' => $isChanged && $replaceProduct ? null : $currentItem->sales_page_id,
                    'product_name' => $isChanged && $replaceProduct ? $targetProduct->name : $currentItem->product_name,
                    'variant_name' => $isChanged ? $target->label : $currentItem->variant_name,
                    'sku' => $isChanged ? $target->sku : $currentItem->sku,
                    'options_snapshot' => $isChanged && in_array($changeType, ['variant', 'product'], true)
                        ? json_encode($options->all(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
                        : $currentItem->options_snapshot,
                    'customization_text' => $currentItem->customization_text,
                    'quantity' => $isChanged && $changeType === 'quantity' ? $quantity : $currentItem->quantity,
                    'catalog_unit_price' => $currentItem->catalog_unit_price,
                    'applied_unit_price' => $isChanged && $changeType === 'price' ? $unitPrice : $currentItem->applied_unit_price,
                    'is_price_overridden' => $isChanged && $changeType === 'price' ? true : $currentItem->is_price_overridden,
                    'price_change_reason' => $isChanged && $changeType === 'price' ? $reason : $currentItem->price_change_reason,
                    'price_origin' => $isChanged && $changeType === 'price' ? 3 : $currentItem->price_origin,
                    'promotion_snapshot' => $isChanged && $changeType === 'price' ? null : $currentItem->promotion_snapshot,
                    'unit_cost_snapshot' => $currentItem->unit_cost_snapshot,
                    'line_total' => $isChanged && $changeType === 'quantity'
                        ? number_format((int) round((float) $currentItem->applied_unit_price * 100) * (int) $quantity / 100, 2, '.', '')
                        : ($isChanged && $changeType === 'price'
                            ? (string) BigDecimal::of($unitPrice)->multipliedBy((int) $currentItem->quantity)->toScale(2)
                            : $currentItem->line_total),
                    'tax_snapshot' => $currentItem->tax_snapshot, 'created_at' => $now,
                ]);
            }

            $db->table('orders')->where('id', $order->id)->update([
                'current_revision_id' => $nextRevisionId, 'lock_version' => $expectedVersion + 1, 'updated_at' => $now,
            ]);
            $this->stock->reserve((int) $order->id, $nextRevisionId, (int) $actor->id);
            $change = ['item_uuid' => $itemUuid, 'from_variant_uuid' => $variants->get($item->variant_id)->uuid,
                'to_variant_uuid' => $target->uuid];
            if ($changeType === 'quantity') {
                $change = ['item_uuid' => $itemUuid, 'from_quantity' => (int) $item->quantity, 'to_quantity' => $quantity];
            } elseif ($changeType === 'price') {
                $change = [
                    'item_uuid' => $itemUuid, 'from_unit_price' => (string) $item->applied_unit_price,
                    'to_unit_price' => $unitPrice, 'reason' => $reason,
                ];
            }
            if ($replaceProduct) {
                $change['from_product_uuid'] = $products->get($item->product_id)->uuid;
                $change['to_product_uuid'] = $targetProduct->uuid;
            }
            $activityProperties = [
                'order_uuid' => $orderUuid, 'revision_uuid' => $revisionUuid, 'next_revision_id' => $nextRevisionId,
                'item_uuid' => $itemUuid, 'new_item_uuid' => $nextItemUuid,
            ];
            if ($changeType !== 'quantity' && $changeType !== 'price') {
                $activityProperties['from_variant_uuid'] = $change['from_variant_uuid'];
                $activityProperties['to_variant_uuid'] = $target->uuid;
            } elseif ($changeType === 'quantity') {
                $activityProperties['from_quantity'] = $change['from_quantity'];
                $activityProperties['to_quantity'] = $quantity;
            } else {
                $activityProperties['from_unit_price'] = $change['from_unit_price'];
                $activityProperties['to_unit_price'] = $unitPrice;
                $activityProperties['reason'] = $reason;
            }
            $db->table('order_history')->insert([
                'uuid' => (string) Str::uuid(), 'order_id' => $order->id, 'previous_revision_id' => $revision->id,
                'next_revision_id' => $nextRevisionId, 'actor_id' => $actor->id,
                'action' => match ($changeType) {
                    'price' => 'price_negotiated',
                    'product' => 'product_replaced', 'quantity' => 'quantity_changed', default => 'variant_changed',
                },
                'previous_status' => (int) $order->commercial_status, 'new_status' => (int) $order->commercial_status,
                'changes' => json_encode($change, JSON_THROW_ON_ERROR),
                'note' => $changeType === 'quantity'
                    ? 'Quantité modifiée de '.$item->quantity.' à '.$quantity.' ; réservation de stock recalculée.'
                    : ($changeType === 'price'
                        ? 'Prix négocié de '.$item->applied_unit_price.' à '.$unitPrice.' ; motif : '.$reason
                        : ($replaceProduct
                    ? 'Produit remplacé de « '.$products->get($item->product_id)->name.' » par « '.$targetProduct->name.' ». '
                        .'Variante : « '.$variants->get($item->variant_id)->label.' » vers « '.$target->label.' ». '
                        .'Le prix enregistré dans la commande est conservé.'
                    : 'Variante modifiée de « '.$variants->get($item->variant_id)->label.' » vers « '.$target->label.' ». ')),
                'correlation_id' => (string) Str::uuid(), 'origin' => 1, 'created_at' => $now,
            ]);
            activity()->causedBy($actor)->performedOn(Order::query()->findOrFail($order->id))
                ->event(match ($changeType) {
                    'product' => 'order.product_replaced', 'quantity' => 'order.quantity_changed',
                    'price' => 'order.price_negotiated', default => 'order.variant_changed',
                })->withProperties($activityProperties)->log(match ($changeType) {
                    'product' => 'Produit d’article remplacé avant expédition.',
                    'quantity' => 'Quantité d’article modifiée avant expédition.',
                    'price' => 'Prix négocié d’article modifié avant expédition.',
                    default => 'Variante d’article modifiée avant expédition.',
                });
        }, 3);
    }
}
