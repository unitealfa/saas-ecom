<?php

namespace App\Services\Tenant\Orders;

use App\Models\Tenant\Orders\Order;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class OrderConfirmation
{
    public function __construct(private readonly OrderStockReservation $stock) {}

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
                || (int) $order->current_revision_id !== (int) $revision->id || (int) $order->lock_version !== $expectedVersion) {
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

    private function revisionHash(\Illuminate\Database\Connection $db, object $revision): string
    {
        $revisionFields = ['uuid', 'order_id', 'revision_number', 'currency', 'country_code', 'legal_seller_snapshot',
            'shipping_tax_snapshot', 'recipient_last_name', 'recipient_first_name', 'phone', 'secondary_phone', 'email',
            'address', 'province_uuid', 'municipality_uuid', 'province_name', 'municipality_name', 'postal_code',
            'delivery_mode', 'pickup_point_uuid', 'pickup_point_snapshot', 'catalog_subtotal', 'applied_subtotal',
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
