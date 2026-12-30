<?php

namespace App\Services\Tenant\Orders;

use App\Models\Central\Shipping\PickupPoint;
use App\Models\Tenant\Orders\Order;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use App\Services\Tenant\Shipping\CustomerShippingRates;
use Brick\Math\BigDecimal;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class OrderConfirmation
{
    public function __construct(private readonly OrderStockReservation $stock,
        private readonly CustomerShippingRates $shippingRates) {}

    /** @param array{delivery_mode: int, address?: ?string, pickup_point_uuid?: ?string, customer_shipping_fee: string} $data */
    public function defineDelivery(User $actor, string $uuid, int $expectedVersion, string $revisionUuid, array $data): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $uuid, $expectedVersion, $revisionUuid, $data): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('confirm', Order::class);
            $db = DB::connection('tenant');
            $order = $db->table('orders')->where('uuid', $uuid)->lockForUpdate()->first();
            abort_if($order === null, 404);
            $revision = $db->table('order_revisions')->where('uuid', $revisionUuid)
                ->where('order_id', $order->id)->lockForUpdate()->first();
            if ($revision === null || $order->cancelled_at !== null
                || (int) $order->commercial_status !== 1 || $order->confirmed_revision_id !== null
                || (int) $order->current_revision_id !== (int) $revision->id
                || (int) $order->lock_version !== $expectedVersion) {
                throw ValidationException::withMessages(['order' => 'La commande a changé ou sa livraison est déjà définie. Actualisez la page.']);
            }

            $mode = (int) $data['delivery_mode'];
            if (! in_array($mode, [1, 2], true)) {
                throw ValidationException::withMessages(['delivery_mode' => 'Choisissez un mode de livraison valide.']);
            }
            $previousCarrierSnapshot = is_string($revision->carrier_snapshot)
                ? json_decode($revision->carrier_snapshot, true)
                : null;
            $deliverySource = (string) ($data['delivery_source']
                ?? ($revision->carrier_uuid === null ? 'shop' : 'carrier'));
            if ($deliverySource === 'shop' && $mode !== 1) {
                throw ValidationException::withMessages(['delivery_mode' => 'La livraison par la boutique est disponible à domicile uniquement.']);
            }
            if ($deliverySource === 'private_courier') {
                $courier = $db->table('shipping_providers as p')->join('users as u', 'u.id', '=', 'p.user_id')
                    ->where('p.uuid', $data['private_courier_uuid'] ?? '')
                    ->whereIn('p.type', [2, 3])->where('p.is_active', true)->whereNull('p.quota_disabled_at')->whereNull('p.deleted_at')
                    ->where('u.status', 1)->where('u.membership_status', 1)->whereNotNull('u.joined_at')
                    ->whereNotNull('u.email_verified_at')->whereNull('u.deleted_at')->whereNull('u.quota_disabled_at')
                    ->first(['p.uuid', 'p.name', 'p.user_id']);
                if ($courier === null) {
                    throw ValidationException::withMessages(['private_courier_uuid' => 'Choisissez un livreur actif de cette boutique.']);
                }
                $carrierSnapshot = [
                    'type' => 'private_courier', 'uuid' => (string) $courier->uuid,
                    'name' => (string) $courier->name, 'rate' => null,
                ];
            } else {
                $carrierSnapshot = $deliverySource === 'shop' && is_array($previousCarrierSnapshot)
                    && ($previousCarrierSnapshot['type'] ?? null) === 'shop_delivery'
                    ? $previousCarrierSnapshot
                    : $this->shippingRates->checkoutSelection(
                        $deliverySource,
                        isset($data['carrier_uuid']) ? (string) $data['carrier_uuid'] : null,
                        (string) $revision->province_uuid, (string) $revision->municipality_uuid, $mode,
                    );
            }
            $address = $mode === 1 ? trim((string) ($data['address'] ?? '')) : null;
            $point = null;
            $pointSnapshot = null;
            if ($mode === 1 && $address === '') {
                throw ValidationException::withMessages(['address' => 'Saisissez l’adresse communiquée par le client.']);
            }
            if ($mode === 2) {
                $point = PickupPoint::with(['carrier', 'province', 'municipality'])
                    ->where('uuid', $data['pickup_point_uuid'] ?? '')
                    ->where('is_carrier_active', true)->whereHas('carrier', fn ($query) => $query->active())->first();
                if ($point === null || $point->carrier->uuid !== $carrierSnapshot['uuid']
                    || $point->province->uuid !== $revision->province_uuid
                    || ($point->municipality !== null && $point->municipality->uuid !== $revision->municipality_uuid)) {
                    throw ValidationException::withMessages(['pickup_point_uuid' => 'Choisissez un bureau actif dans la zone de la commande.']);
                }
                $pointSnapshot = json_encode([
                    'uuid' => $point->uuid, 'carrier_uuid' => $point->carrier->uuid,
                    'carrier_name' => $point->carrier->name, 'external_code' => $point->external_code,
                    'name' => $point->name, 'address' => $point->address, 'phone' => $point->phone,
                    'map_url' => $point->map_url, 'province_uuid' => $point->province->uuid,
                    'municipality_uuid' => $point->municipality?->uuid, 'reference_version' => $point->reference_version,
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }

            if ($deliverySource === 'carrier') {
                $rate = $carrierSnapshot['rate'] ?? null;
                if (! is_array($rate) || ! is_string($rate['amount'] ?? null)) {
                    throw ValidationException::withMessages(['carrier_uuid' => 'Aucun tarif vérifié n’est disponible pour cette zone et ce mode. Choisissez une autre entreprise.']);
                }
                $fee = BigDecimal::of($rate['amount'])->toScale(2);
            } elseif ($deliverySource === 'shop') {
                $rate = $this->shippingRates->shopDeliveryRate((string) $revision->province_uuid, (string) $revision->municipality_uuid);
                if ($rate === null) {
                    throw ValidationException::withMessages(['delivery_source' => 'Aucun tarif actif de la boutique ne couvre cette zone.']);
                }
                $fee = BigDecimal::of($rate['amount'])->toScale(2);
            } else {
                $fee = BigDecimal::of((string) $data['customer_shipping_fee'])->toScale(2);
            }
            $total = BigDecimal::of((string) $revision->applied_subtotal)->plus($fee)
                ->plus((string) $revision->return_cost_recovery_amount)->toScale(2);
            if ($total->isGreaterThan('999999999999.99')) {
                throw ValidationException::withMessages(['customer_shipping_fee' => 'Le total dépasse la limite autorisée.']);
            }
            $items = $db->table('order_items')->where('revision_id', $revision->id)->orderBy('id')->lockForUpdate()->get();
            if ($items->isEmpty() || ! $items->every(fn ($item): bool => (int) $item->reservation_status === 1)) {
                throw ValidationException::withMessages(['stock' => 'Les réservations de stock ne sont plus actives.']);
            }

            $this->stock->release((int) $order->id, (int) $revision->id);
            $now = now();
            $nextRevisionId = $db->table('order_revisions')->insertGetId([
                'uuid' => (string) Str::uuid(), 'order_id' => $order->id, 'author_id' => $actor->id,
                'free_shipping_rule_id' => null, 'pickup_point_uuid' => $point?->uuid,
                'carrier_uuid' => $carrierSnapshot['uuid'],
                'carrier_snapshot' => json_encode($carrierSnapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'province_uuid' => $revision->province_uuid, 'municipality_uuid' => $revision->municipality_uuid,
                'revision_number' => (int) $revision->revision_number + 1, 'currency' => $revision->currency,
                'country_code' => $revision->country_code, 'legal_seller_snapshot' => $revision->legal_seller_snapshot,
                'shipping_tax_snapshot' => $revision->shipping_tax_snapshot, 'reason' => 'Livraison confirmée avec le client.',
                'recipient_last_name' => $revision->recipient_last_name, 'recipient_first_name' => $revision->recipient_first_name,
                'phone' => $revision->phone, 'secondary_phone' => $revision->secondary_phone, 'email' => $revision->email,
                'address' => $address, 'province_name' => $revision->province_name, 'municipality_name' => $revision->municipality_name,
                'postal_code' => $revision->postal_code, 'delivery_mode' => $mode, 'pickup_point_snapshot' => $pointSnapshot,
                'catalog_subtotal' => $revision->catalog_subtotal, 'applied_subtotal' => $revision->applied_subtotal,
                'customer_shipping_fee' => (string) $fee, 'shipping_discount' => '0.00', 'shipping_charge_bearer' => 1,
                'merchant_shipping_amount' => '0.00', 'return_cost_recovery_amount' => $revision->return_cost_recovery_amount,
                'return_cost_recovery_reason' => $revision->return_cost_recovery_reason,
                'order_total' => (string) $total, 'amount_to_collect' => (string) $total,
                'customer_note' => $revision->customer_note, 'sales_terms_version' => $revision->sales_terms_version,
                'sales_terms_snapshot' => $revision->sales_terms_snapshot, 'created_at' => $now,
            ]);
            foreach ($items as $item) {
                $db->table('order_items')->insert([
                    'uuid' => (string) Str::uuid(), 'revision_id' => $nextRevisionId,
                    'variant_id' => $item->variant_id, 'product_id' => $item->product_id,
                    'promotion_id' => $item->promotion_id, 'sales_page_id' => $item->sales_page_id,
                    'product_name' => $item->product_name, 'variant_name' => $item->variant_name, 'sku' => $item->sku,
                    'options_snapshot' => $item->options_snapshot, 'customization_text' => $item->customization_text,
                    'quantity' => $item->quantity, 'catalog_unit_price' => $item->catalog_unit_price,
                    'applied_unit_price' => $item->applied_unit_price, 'is_price_overridden' => $item->is_price_overridden,
                    'price_change_reason' => $item->price_change_reason, 'price_origin' => $item->price_origin,
                    'promotion_snapshot' => $item->promotion_snapshot, 'unit_cost_snapshot' => $item->unit_cost_snapshot,
                    'line_total' => $item->line_total, 'tax_snapshot' => $item->tax_snapshot, 'created_at' => $now,
                ]);
            }
            $db->table('orders')->where('id', $order->id)->update([
                'current_revision_id' => $nextRevisionId, 'lock_version' => $expectedVersion + 1, 'updated_at' => $now,
            ]);
            $this->stock->reserve((int) $order->id, (int) $nextRevisionId);
            $db->table('order_history')->insert([
                'uuid' => (string) Str::uuid(), 'order_id' => $order->id,
                'previous_revision_id' => $revision->id, 'next_revision_id' => $nextRevisionId,
                'actor_id' => $actor->id, 'action' => 'delivery_defined', 'previous_status' => 1,
                'new_status' => 1, 'note' => 'Mode et frais de livraison confirmés avec le client.',
                'correlation_id' => (string) Str::uuid(), 'origin' => 1, 'created_at' => $now,
            ]);
            activity()->causedBy($actor)->performedOn(Order::query()->findOrFail($order->id))
                ->event('order.delivery_defined')->withProperties([
                    'order_uuid' => $uuid, 'previous_revision_uuid' => $revisionUuid,
                    'delivery_mode' => $mode, 'customer_shipping_fee' => (string) $fee,
                ])->log('Livraison définie après échange avec le client.');
        }, 3);
    }

    public function confirm(User $actor, string $uuid, int $expectedVersion, string $revisionUuid): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $uuid, $expectedVersion, $revisionUuid): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('confirm', Order::class);
            $db = DB::connection('tenant');
            $order = $db->table('orders')->where('uuid', $uuid)->lockForUpdate()->first();
            abort_if($order === null, 404);
            $revision = $db->table('order_revisions')->where('uuid', $revisionUuid)->where('order_id', $order->id)->first();
            $key = 'order.validate:'.$uuid.':'.$revisionUuid;
            $requestHash = $revision === null ? null : $this->revisionHash($db, $revision);
            $prior = $db->table('activity_log')->where('operation_key', $key)->first();
            if ($prior !== null) {
                $properties = json_decode((string) $prior->properties, true);
                if ($revision === null || $prior->event !== 'order.validated'
                    || $prior->subject_type !== (new Order)->getMorphClass() || (int) $prior->subject_id !== (int) $order->id
                    || (int) $order->confirmed_revision_id !== (int) $revision->id
                    || ! is_array($properties) || ! is_string($properties['request_hash'] ?? null)
                    || ! hash_equals($properties['request_hash'], $requestHash)) {
                    throw ValidationException::withMessages(['order' => 'La validation précédente ne correspond plus à cette commande.']);
                }
                $active = $db->table('order_items')->where('revision_id', $revision->id)->get(['reservation_status']);
                if ($active->isEmpty() || ! $active->every(fn ($item): bool => (int) $item->reservation_status === 1)) {
                    throw ValidationException::withMessages(['stock' => 'La réservation validée n’est plus disponible.']);
                }

                return;
            }
            if ($revision === null || $order->cancelled_at !== null || (int) $order->commercial_status !== 1
                || (int) $order->current_revision_id !== (int) $revision->id || (int) $order->lock_version !== $expectedVersion
                || $revision->delivery_mode === null || $revision->order_total === null || $revision->amount_to_collect === null) {
                throw ValidationException::withMessages(['order' => 'La commande a changé ou ne peut plus être confirmée.']);
            }
            $items = $db->table('order_items')->where('revision_id', $revision->id)->get(['reservation_status']);
            if ($items->isEmpty() || ! $items->every(fn ($item): bool => (int) $item->reservation_status === 1)) {
                throw ValidationException::withMessages(['stock' => 'La commande ne dispose pas de réservations actives.']);
            }
            $this->stock->reserve((int) $order->id, (int) $revision->id);
            $now = now();
            $db->table('orders')->where('id', $order->id)->update(['commercial_status' => 2,
                'confirmed_revision_id' => $revision->id, 'validated_at' => $now, 'confirmation_owner_id' => $actor->id,
                'lock_version' => $expectedVersion + 1, 'updated_at' => $now]);
            $db->table('order_history')->insert(['uuid' => (string) Str::uuid(), 'order_id' => $order->id,
                'previous_revision_id' => $revision->id, 'next_revision_id' => $revision->id, 'actor_id' => $actor->id,
                'action' => 'confirmed', 'previous_status' => 1, 'new_status' => 2,
                'correlation_id' => (string) Str::uuid(), 'origin' => 1, 'created_at' => $now]);
            $subject = Order::query()->findOrFail($order->id);
            activity()->causedBy($actor)->performedOn($subject)->event('order.validated')->tap(function ($activity) use ($key): void {
                $activity->operation_key = $key;
                $activity->performed_at = now();
            })->withProperties([
                'order_uuid' => $uuid, 'revision_uuid' => $revisionUuid, 'request_hash' => $requestHash,
            ])->log('Commande confirmée après échange avec le client.');
        }, 3);
    }

    private function revisionHash(Connection $db, object $revision): string
    {
        $revisionFields = ['uuid', 'order_id', 'revision_number', 'currency', 'country_code', 'legal_seller_snapshot',
            'shipping_tax_snapshot', 'recipient_last_name', 'recipient_first_name', 'phone', 'secondary_phone', 'email',
            'address', 'province_uuid', 'municipality_uuid', 'province_name', 'municipality_name', 'postal_code',
            'delivery_mode', 'pickup_point_uuid', 'pickup_point_snapshot', 'carrier_uuid', 'carrier_snapshot',
            'catalog_subtotal', 'applied_subtotal',
            'customer_shipping_fee', 'shipping_discount', 'shipping_charge_bearer', 'merchant_shipping_amount',
            'return_cost_recovery_amount', 'return_cost_recovery_reason', 'order_total', 'amount_to_collect',
            'customer_note', 'sales_terms_version', 'sales_terms_snapshot', 'free_shipping_rule_id'];
        $items = $db->table('order_items')->where('revision_id', $revision->id)->orderBy('uuid')->get([
            'uuid', 'product_id', 'variant_id', 'sales_page_id', 'promotion_id', 'product_name', 'variant_name', 'sku',
            'options_snapshot', 'customization_text', 'quantity', 'catalog_unit_price', 'applied_unit_price',
            'is_price_overridden', 'price_change_reason', 'price_origin', 'promotion_snapshot', 'unit_cost_snapshot',
            'line_total', 'tax_snapshot',
        ])->all();

        return hash('sha256', json_encode(['version' => 1,
            'revision' => array_intersect_key((array) $revision, array_flip($revisionFields)), 'items' => $items,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
