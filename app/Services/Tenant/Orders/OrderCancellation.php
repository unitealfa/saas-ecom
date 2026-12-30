<?php

namespace App\Services\Tenant\Orders;

use App\Models\Tenant\Orders\Order;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class OrderCancellation
{
    public function __construct(private readonly OrderStockReservation $stock) {}

    public function cancel(User $actor, string $uuid, int $expectedVersion, ?string $reason): void
    {
        abort_unless(tenancy()->initialized, 403);
        DB::connection('tenant')->transaction(function () use ($actor, $uuid, $expectedVersion, $reason): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('cancel', Order::class);
            $reason = trim((string) $reason);
            if ($reason === '') {
                throw ValidationException::withMessages(['reason' => 'Indiquez le motif de l’annulation.']);
            }
            $db = DB::connection('tenant');
            $order = $db->table('orders')->where('uuid', $uuid)->lockForUpdate()->first();
            abort_if($order === null, 404);
            if ($order->cancelled_at !== null) {
                return;
            }
            if ((int) $order->lock_version !== $expectedVersion || (int) $order->commercial_status !== 1
                || $order->current_revision_id === null || $order->confirmed_revision_id !== null) {
                throw ValidationException::withMessages(['order' => 'La commande a changé ou ne peut plus être annulée.']);
            }
            $items = $db->table('order_items')->where('revision_id', $order->current_revision_id)->get(['reservation_status']);
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['order' => 'La commande ne contient aucun article.']);
            }
            if (! $items->every(fn ($item): bool => $item->reservation_status === null)) {
                $this->stock->release((int) $order->id, (int) $order->current_revision_id);
            }
            $now = now();
            $db->table('orders')->where('id', $order->id)->update(['cancelled_at' => $now,
                'cancelled_by_id' => $actor->id, 'cancellation_reason' => $reason,
                'lock_version' => $expectedVersion + 1, 'updated_at' => $now]);
            $db->table('order_history')->insert(['uuid' => (string) Str::uuid(), 'order_id' => $order->id,
                'previous_revision_id' => $order->current_revision_id, 'next_revision_id' => $order->current_revision_id,
                'actor_id' => $actor->id, 'action' => 'cancelled', 'previous_status' => 1, 'new_status' => 1,
                'note' => $reason, 'correlation_id' => (string) Str::uuid(), 'origin' => 1, 'created_at' => $now]);
            activity()->causedBy($actor)->event('order_cancelled')->withProperties(['order_uuid' => $uuid])
                ->log('Commande annulée et réservation libérée.');
        }, 3);
    }
}
