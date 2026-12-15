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

final class StockTransformation
{
    public function __construct(private readonly StockManager $stock) {}

    public static function rules(): array
    {
        return [
            'destination_uuid' => ['required', 'uuid'],
            'source_quantity' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'destination_quantity' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'reason' => ['required', 'string', 'max:8000'],
            'source_state' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'destination_state' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'operation_uuid' => ['required', 'uuid:4'],
        ];
    }

    public function run(User $actor, string $sourceUuid, array $input): void
    {
        abort_unless(tenancy()->initialized, 403);
        $data = Validator::make($input, self::rules())->validate();
        if (trim($data['reason']) === '' || strtolower($sourceUuid) === strtolower($data['destination_uuid'])) {
            throw ValidationException::withMessages(['destination_uuid' => 'Choisissez une autre variante et indiquez un motif.']);
        }

        DB::connection('tenant')->transaction(function () use ($actor, $sourceUuid, $data): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('transform', ProductVariant::class);
            $refs = ProductVariant::whereIn('uuid', [$sourceUuid, $data['destination_uuid']])->get();
            if ($refs->count() !== 2) {
                throw ValidationException::withMessages(['destination_uuid' => 'Variante indisponible.']);
            }
            $products = Product::whereIn('id', $refs->pluck('product_id')->unique())->orderBy('uuid')->lockForUpdate()->get();
            if ($products->count() !== $refs->pluck('product_id')->unique()->count()) {
                throw ValidationException::withMessages(['destination_uuid' => 'Produit indisponible.']);
            }
            $variants = ProductVariant::whereIn('uuid', [$sourceUuid, $data['destination_uuid']])->orderBy('uuid')->lockForUpdate()->get()->keyBy('uuid');
            $source = $variants->get($sourceUuid);
            $destination = $variants->get($data['destination_uuid']);
            if (! $source || ! $destination) {
                throw ValidationException::withMessages(['destination_uuid' => 'Variante indisponible.']);
            }
            $db = DB::connection('tenant');
            $key = 'stock-transform:'.strtolower($data['operation_uuid']);
            $oldSource = $db->table('stock_movements')->where('operation_key', $key.':out')->first();
            $oldDestination = $db->table('stock_movements')->where('operation_key', $key.':in')->first();
            if ($oldSource || $oldDestination) {
                if (! $oldSource || ! $oldDestination || (int) $oldSource->variant_id !== $source->id || (int) $oldDestination->variant_id !== $destination->id
                    || (int) $oldSource->physical_delta !== -(int) $data['source_quantity'] || (int) $oldDestination->physical_delta !== (int) $data['destination_quantity']
                    || (int) $oldSource->actor_id !== $actor->id || $oldSource->note !== $data['reason'] || $oldSource->correlation_id !== $oldDestination->correlation_id) {
                    throw ValidationException::withMessages(['operation_uuid' => 'Cette opération correspond à une autre demande.']);
                }
                return;
            }
            if (! hash_equals($this->stock->state($source), $data['source_state']) || ! hash_equals($this->stock->state($destination), $data['destination_state'])) {
                throw ValidationException::withMessages(['stock' => 'Une variante a changé. Rechargez la page.']);
            }
            foreach ([$source, $destination] as $variant) {
                if (! $this->stock->consistent($variant)) {
                    throw ValidationException::withMessages(['stock' => 'Les soldes de stock ne correspondent pas à leur historique.']);
                }
            }
            if (! $db->table('stock_movements')->where('variant_id', $source->id)->exists()) {
                throw ValidationException::withMessages(['stock' => 'Enregistrez le stock initial de la variante source avant la transformation.']);
            }
            $destinationHasHistory = $db->table('stock_movements')->where('variant_id', $destination->id)->exists();
            $out = (int) $data['source_quantity'];
            $in = (int) $data['destination_quantity'];
            if ($out > $source->physical_stock - $source->reserved_stock || $in > 2147483647 - $destination->physical_stock) {
                throw ValidationException::withMessages(['stock' => 'Stock disponible insuffisant ou capacité de la variante destination dépassée.']);
            }
            [$whole, $fraction] = explode('.', (string) $source->unit_cost);
            $cents = ((int) $whole * 100 + (int) $fraction) * $out;
            $unitCents = intdiv($cents + intdiv($in, 2), $in);
            if ($unitCents > 99999999) {
                throw ValidationException::withMessages(['destination_quantity' => 'Le coût unitaire calculé dépasse la capacité du journal.']);
            }
            $destinationCost = intdiv($unitCents, 100).'.'.str_pad((string) ($unitCents % 100), 2, '0', STR_PAD_LEFT);
            $correlation = (string) Str::uuid();
            if (! $destinationHasHistory) {
                // A consistent variant without movements has zero balances. Record that
                // opening explicitly before the first transformed units arrive.
                $db->table('stock_movements')->insert(['uuid' => (string) Str::uuid(), 'variant_id' => $destination->id, 'actor_id' => $actor->id,
                    'variant_sequence' => 1, 'type' => 1, 'physical_delta' => 0, 'reserved_delta' => 0, 'quarantine_delta' => 0,
                    'return_received_delta' => 0, 'return_restocked_delta' => 0, 'return_lost_delta' => 0, 'return_missing_delta' => 0,
                    'physical_before' => 0, 'physical_after' => 0, 'reserved_before' => 0, 'reserved_after' => 0,
                    'quarantine_before' => 0, 'quarantine_after' => 0, 'unit_cost_snapshot' => $destination->unit_cost,
                    'loss_amount' => '0.00', 'operation_key' => $key.':initial', 'correlation_id' => $correlation,
                    'note' => 'Ouverture à zéro avant transformation.', 'created_at' => now()]);
            }
            foreach ([[$source, -$out, $source->unit_cost, ':out'], [$destination, $in, $destinationCost, ':in']] as [$variant, $delta, $cost, $suffix]) {
                $before = (int) $variant->physical_stock;
                $sequence = (int) $db->table('stock_movements')->where('variant_id', $variant->id)->max('variant_sequence') + 1;
                $db->table('stock_movements')->insert(['uuid' => (string) Str::uuid(), 'variant_id' => $variant->id, 'actor_id' => $actor->id,
                    'variant_sequence' => $sequence, 'type' => 9, 'physical_delta' => $delta, 'reserved_delta' => 0, 'quarantine_delta' => 0,
                    'return_received_delta' => 0, 'return_restocked_delta' => 0, 'return_lost_delta' => 0, 'return_missing_delta' => 0,
                    'physical_before' => $before, 'physical_after' => $before + $delta, 'reserved_before' => $variant->reserved_stock,
                    'reserved_after' => $variant->reserved_stock, 'quarantine_before' => $variant->quarantine_stock, 'quarantine_after' => $variant->quarantine_stock,
                    'unit_cost_snapshot' => $cost, 'loss_amount' => '0.00', 'operation_key' => $key.$suffix, 'correlation_id' => $correlation,
                    'note' => $data['reason'], 'created_at' => now()]);
                $variant->forceFill(['physical_stock' => $before + $delta, 'used_at' => $variant->used_at ?? now()])->save();
            }
            activity()->causedBy($actor)->performedOn($source)->event('stock_transformed')->withProperties([
                'destination_uuid' => $destination->uuid, 'source_quantity' => $out, 'destination_quantity' => $in,
                'correlation_id' => $correlation, 'reason' => $data['reason'], 'destination_unit_cost' => $destinationCost,
            ])->log('Transformation de stock enregistrée.');
        }, 3);
    }
}
