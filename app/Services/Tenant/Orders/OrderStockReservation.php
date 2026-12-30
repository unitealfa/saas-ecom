<?php

namespace App\Services\Tenant\Orders;

use App\Enums\Tenant\Products\PublicationStatusEnum;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductVariant;
use App\Services\Tenant\Stock\StockManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/** Called inside the transaction that creates or cancels an order. */
final class OrderStockReservation
{
    public function __construct(private readonly StockManager $stock) {}

    public function reserve(int $orderId, int $revisionId, ?int $actorId = null): void
    {
        $this->change($orderId, $revisionId, true, $actorId);
    }

    public function release(int $orderId, int $revisionId, ?int $actorId = null): void
    {
        $this->change($orderId, $revisionId, false, $actorId);
    }

    private function change(int $orderId, int $revisionId, bool $reserve, ?int $actorId): void
    {
        abort_unless(tenancy()->initialized, 403);
        $db = DB::connection('tenant');
        if ($db->transactionLevel() < 1) {
            throw new LogicException('La réservation exige une transaction de commande.');
        }
        $order = $db->table('orders')->where('id', $orderId)->lockForUpdate()->first();
        if ($order === null || (int) $order->current_revision_id !== $revisionId) {
            throw ValidationException::withMessages(['order' => 'La commande a changé. Rechargez la page.']);
        }
        $revision = $db->table('order_revisions')->where('id', $revisionId)->where('order_id', $orderId)->first();
        if ($revision === null) {
            throw new LogicException('Révision de commande introuvable.');
        }
        $references = $db->table('order_items')->where('revision_id', $revisionId)->orderBy('id')->get();
        if ($references->isEmpty()) {
            throw ValidationException::withMessages(['order' => 'La commande ne contient aucun article.']);
        }
        $products = Product::withTrashed()->whereIn('id', $references->pluck('product_id')->unique())
            ->orderBy('uuid')->lockForUpdate()->get()->keyBy('id');
        $variants = ProductVariant::withTrashed()->whereIn('id', $references->pluck('variant_id')->unique())
            ->orderBy('uuid')->lockForUpdate()->get()->keyBy('id');
        $items = $db->table('order_items')->where('revision_id', $revisionId)->orderBy('id')->lockForUpdate()->get();
        if ($items->count() !== $references->count() || $variants->count() !== $items->pluck('variant_id')->unique()->count()
            || $products->count() !== $items->pluck('product_id')->unique()->count()) {
            throw new LogicException('Les articles de commande sont incohérents.');
        }
        $target = $reserve ? 1 : 2;
        $alreadyApplied = $items->every(fn ($item): bool => (int) $item->reservation_status === $target);
        if ($alreadyApplied && ! $reserve) {
            return;
        }
        if (! $alreadyApplied && ! $items->every(fn ($item): bool => $reserve ? $item->reservation_status === null : (int) $item->reservation_status === 1)) {
            throw ValidationException::withMessages(['stock' => 'Les réservations ont changé. Actualisez la commande.']);
        }
        foreach ($variants as $variant) {
            $product = $products->get($variant->product_id);
            if ($reserve && ! $alreadyApplied && ($variant->trashed() || ! $variant->is_active || $product === null || $product->trashed()
                || $product->status !== PublicationStatusEnum::PUBLISHED || $product->quota_disabled_at !== null)) {
                throw ValidationException::withMessages(['stock' => 'Un article n’est plus disponible. Actualisez votre panier.']);
            }
            if (! $this->stock->consistent($variant, $this->stock->reconciliation($variant, true))) {
                throw ValidationException::withMessages(['stock' => 'Le stock est incohérent ; un rapprochement est nécessaire.']);
            }
            $quantity = (int) $items->where('variant_id', $variant->id)->sum('quantity');
            if ($quantity <= 0 || ($reserve && ! $alreadyApplied && $quantity > $variant->physical_stock - $variant->reserved_stock)
                || (! $reserve && $quantity > $variant->reserved_stock)) {
                throw ValidationException::withMessages(['stock' => $reserve
                    ? 'Le stock disponible est insuffisant pour cette commande.' : 'La réservation ne correspond plus au stock.']);
            }
        }
        if ($alreadyApplied) {
            return;
        }
        $correlation = (string) Str::uuid();
        foreach ($items as $item) {
            $variant = $variants->get($item->variant_id);
            $quantity = (int) $item->quantity;
            $before = (int) $variant->reserved_stock;
            $after = $before + ($reserve ? $quantity : -$quantity);
            $now = now();
            $db->table('stock_movements')->insert([
                'uuid' => (string) Str::uuid(), 'variant_id' => $variant->id, 'order_item_id' => $item->id,
                'actor_id' => $actorId,
                'variant_sequence' => (int) $db->table('stock_movements')->where('variant_id', $variant->id)
                    ->orderByDesc('variant_sequence')->lockForUpdate()->value('variant_sequence') + 1,
                'type' => $reserve ? 3 : 4, 'physical_delta' => 0, 'reserved_delta' => $reserve ? $quantity : -$quantity,
                'quarantine_delta' => 0, 'return_received_delta' => 0, 'return_restocked_delta' => 0,
                'return_lost_delta' => 0, 'return_missing_delta' => 0,
                'physical_before' => $variant->physical_stock, 'physical_after' => $variant->physical_stock,
                'reserved_before' => $before, 'reserved_after' => $after,
                'quarantine_before' => $variant->quarantine_stock, 'quarantine_after' => $variant->quarantine_stock,
                'unit_cost_snapshot' => $item->unit_cost_snapshot, 'loss_amount' => '0.00',
                'operation_key' => 'order:'.$order->uuid.':item:'.$item->uuid.':'.($reserve ? 'reserve' : 'release'),
                'correlation_id' => $correlation, 'created_at' => $now,
            ]);
            $variant->forceFill(['reserved_stock' => $after, 'used_at' => $variant->used_at ?? $now])->save();
            $db->table('order_items')->where('id', $item->id)->update($reserve ? [
                'reservation_status' => 1, 'reserved_at' => $now, 'reservation_created_at' => $now, 'reservation_updated_at' => $now,
            ] : ['reservation_status' => 2, 'reservation_released_at' => $now, 'reservation_updated_at' => $now]);
        }
    }
}
