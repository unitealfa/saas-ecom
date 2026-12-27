<?php

namespace App\Services\Tenant\Stock;

use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductVariant;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class StockManager
{
    public static function rules(): array
    {
        return ['type' => ['required', 'integer', 'in:1,2,9'], 'quantity' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'note' => ['nullable', 'required_if:type,9', 'string', 'max:8000'], 'operation_uuid' => ['required', 'uuid:4'],
            'expected_state' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D']];
    }

    public function state(ProductVariant $variant): string
    {
        return hash('sha256', json_encode($variant->getRawOriginal(), JSON_THROW_ON_ERROR));
    }

    public function consistent(ProductVariant $variant, ?array $totals = null): bool
    {
        $totals ??= $this->reconciliation($variant);

        return $totals['physical'] === (int) $variant->physical_stock && $totals['reserved'] === (int) $variant->reserved_stock
            && $totals['quarantine'] === (int) $variant->quarantine_stock && $totals['active_reservations'] === (int) $variant->reserved_stock;
    }

    public function reconciliation(ProductVariant $variant, bool $lock = false): array
    {
        $db = DB::connection('tenant');
        if ($lock && $db->transactionLevel() < 1) {
            throw new \LogicException('Le rapprochement verrouillé exige une transaction.');
        }
        $movements = $db->table('stock_movements')->where('variant_id', $variant->id);
        $reservations = $db->table('order_items')->where('variant_id', $variant->id)->where('reservation_status', 1);
        if ($lock) {
            $movements->lockForUpdate();
            $reservations->lockForUpdate();
        }
        $sum = $movements->selectRaw('COALESCE(SUM(physical_delta), 0) AS p, COALESCE(SUM(reserved_delta), 0) AS r, COALESCE(SUM(quarantine_delta), 0) AS q')->first();
        $active = $reservations->selectRaw('COALESCE(SUM(quantity), 0) AS quantity')->first()->quantity;

        return ['physical' => (int) $sum->p, 'reserved' => (int) $sum->r,
            'quarantine' => (int) $sum->q, 'active_reservations' => (int) $active];
    }

    /** @param array<string, mixed> $input */
    public function record(User $actor, string $variantUuid, array $input): void
    {
        abort_unless(tenancy()->initialized, 403);
        $data = Validator::make($input, self::rules())->validate();
        if ((int) $data['type'] === 9 && trim($data['note'] ?? '') === '') {
            throw ValidationException::withMessages(['note' => 'Un motif est obligatoire pour ajuster le stock.']);
        }
        if ((int) $data['type'] === 2 && (int) $data['quantity'] === 0) {
            throw ValidationException::withMessages(['quantity' => 'La réception doit être supérieure à zéro.']);
        }
        DB::connection('tenant')->transaction(function () use ($actor, $variantUuid, $data): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize((int) $data['type'] === 9 ? 'adjust' : 'record', ProductVariant::class);
            $variantRef = ProductVariant::where('uuid', $variantUuid)->firstOrFail();
            Product::whereKey($variantRef->product_id)->lockForUpdate()->firstOrFail();
            $variant = ProductVariant::where('uuid', $variantUuid)->lockForUpdate()->firstOrFail();
            $db = DB::connection('tenant');
            $key = 'stock:'.strtolower($data['operation_uuid']);
            $prior = $db->table('stock_movements')->where('operation_key', $key)->first();
            if ($prior !== null) {
                if ((int) $prior->variant_id !== $variant->id || (int) $prior->type !== (int) $data['type']
                    || ((int) $data['type'] === 9 ? (int) $prior->physical_after : (int) $prior->physical_delta) !== (int) $data['quantity'] || (string) ($prior->note ?? '') !== (string) ($data['note'] ?? '')
                    || (int) $prior->actor_id !== $actor->id) {
                    throw ValidationException::withMessages(['operation_uuid' => 'Cette opération correspond à une autre demande.']);
                }
                return;
            }
            if (! hash_equals($this->state($variant), $data['expected_state'])) {
                throw ValidationException::withMessages(['stock' => 'La variante a changé. Rechargez la page.']);
            }
            if (! $this->consistent($variant)) {
                throw ValidationException::withMessages(['stock' => 'Les soldes ne correspondent pas à leur historique. Un rapprochement est nécessaire.']);
            }
            $movements = $db->table('stock_movements')->where('variant_id', $variant->id);
            $hasHistory = (clone $movements)->exists();
            if (((int) $data['type'] === 1 && $hasHistory) || ((int) $data['type'] !== 1 && ! $hasHistory)) {
                throw ValidationException::withMessages(['stock' => 'Enregistrez le stock initial une seule fois, avant les réceptions.']);
            }
            $quantity = (int) $data['quantity'];
            $physical = (int) $variant->physical_stock;
            if ((int) $data['type'] !== 9 && $quantity > 2147483647 - $physical) {
                throw ValidationException::withMessages(['quantity' => 'La quantité dépasse la capacité du stock.']);
            }
            $after = (int) $data['type'] === 9 ? $quantity : $physical + $quantity;
            if ((int) $data['type'] === 9 && $after === $physical) {
                throw ValidationException::withMessages(['quantity' => 'Le stock compté est identique au stock actuel ; aucun ajustement nécessaire.']);
            }
            if ($after < (int) $variant->reserved_stock) {
                throw ValidationException::withMessages(['quantity' => 'Le stock compté est inférieur aux unités réservées. Les commandes concernées doivent être traitées avant cet ajustement.']);
            }
            $delta = $after - $physical;
            $sequence = (int) (clone $movements)->max('variant_sequence') + 1;
            $db->table('stock_movements')->insert(['uuid' => (string) Str::uuid(), 'variant_id' => $variant->id, 'actor_id' => $actor->id,
                'variant_sequence' => $sequence, 'type' => (int) $data['type'], 'physical_delta' => $delta,
                'reserved_delta' => 0, 'quarantine_delta' => 0, 'return_received_delta' => 0, 'return_restocked_delta' => 0,
                'return_lost_delta' => 0, 'return_missing_delta' => 0, 'physical_before' => $physical, 'physical_after' => $after,
                'reserved_before' => $variant->reserved_stock, 'reserved_after' => $variant->reserved_stock,
                'quarantine_before' => $variant->quarantine_stock, 'quarantine_after' => $variant->quarantine_stock,
                'unit_cost_snapshot' => $variant->unit_cost, 'loss_amount' => '0.00', 'operation_key' => $key,
                'correlation_id' => (string) Str::uuid(), 'note' => $data['note'] ?? null, 'created_at' => now()]);
            $variant->forceFill(['physical_stock' => $after, 'used_at' => $variant->used_at ?? now()])->save();
            activity()->causedBy($actor)->performedOn($variant)->event('stock_movement_recorded')->withProperties(['operation_key' => $key, 'type' => (int) $data['type'], 'quantity' => $delta])->log('Mouvement de stock enregistré.');
        }, 3);
    }
}
