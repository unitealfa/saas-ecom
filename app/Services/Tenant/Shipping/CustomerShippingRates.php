<?php

namespace App\Services\Tenant\Shipping;

use App\Models\Tenant\Shipping\CustomerShippingRate;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use App\Models\Central\Geography\GeographicArea;
use App\Enums\Central\Geography\GeoZoneTypeEnum;
use App\Services\Central\Geography\GeographyCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CustomerShippingRates
{
    public function __construct(private readonly GeographyCatalog $geography) {}

    public function find(string $province, string $municipality): ?string
    {
        abort_unless(tenancy()->initialized, 403);
        if (! $this->geography->belongsTo($municipality, $province)) {
            return null;
        }
        $rates = DB::connection('tenant')->table('shipping_rates')->where('record_type', 1)
            ->where('delivery_mode', 1)->where('service_type', 1)->where('is_active', true)
            ->whereNull('deleted_at')->where('province_uuid', $province)
            ->where(fn ($query) => $query->where('municipality_uuid', $municipality)->orWhereNull('municipality_uuid'))
            ->orderByRaw('municipality_uuid IS NULL')->value('amount');

        return $rates === null ? null : (string) $rates;
    }

    public function save(User $actor, array $data): void
    {
        abort_unless(tenancy()->initialized, 403);
        $province = $data['province_uuid'];
        $municipality = $data['municipality_uuid'] ?? null;
        if (($data['action'] ?? 'save') !== 'remove' && (! GeographicArea::selectable()->where('uuid', $province)->where('type', GeoZoneTypeEnum::PROVINCE)->exists()
            || ($municipality !== null && ! $this->geography->belongsTo($municipality, $province)))) {
            throw ValidationException::withMessages(['municipality_uuid' => 'Choisissez une wilaya et une commune actives correspondantes.']);
        }
        DB::connection('tenant')->transaction(function () use ($actor, $data, $province, $municipality): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless(tenancy()->initialized && $shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('update', CustomerShippingRate::class);
            $db = DB::connection('tenant');
            $query = $db->table('shipping_rates')->where('record_type', 1)->where('delivery_mode', 1)
                ->where('service_type', 1)->where('province_uuid', $province)->where('is_active', true)->whereNull('deleted_at');
            $municipality === null ? $query->whereNull('municipality_uuid') : $query->where('municipality_uuid', $municipality);
            $rate = $query->lockForUpdate()->first();
            if ($rate !== null && (($data['expected_amount'] ?? null) !== (string) $rate->amount
                || ($data['expected_uuid'] ?? null) !== $rate->uuid)) {
                throw ValidationException::withMessages(['amount' => 'Ce tarif existe déjà ou a changé. Actualisez la page avant de le modifier.']);
            }
            if ($rate === null && (isset($data['expected_amount']) || ($data['action'] ?? 'save') === 'remove')) {
                throw ValidationException::withMessages(['amount' => 'Ce tarif a changé. Actualisez la page.']);
            }
            if ($rate && ($data['action'] ?? 'save') === 'remove') {
                $db->table('shipping_rates')->where('id', $rate->id)->update(['is_active' => false, 'updated_at' => now()]);
            } elseif ($rate) {
                $db->table('shipping_rates')->where('id', $rate->id)->update(['amount' => $data['amount'], 'updated_at' => now()]);
            } else {
                $db->table('shipping_rates')->insert(['uuid' => (string) Str::uuid(), 'record_type' => 1,
                    'delivery_mode' => 1, 'service_type' => 1, 'province_uuid' => $province,
                    'municipality_uuid' => $municipality, 'amount' => $data['amount'], 'is_active' => true,
                    'created_at' => now(), 'updated_at' => now()]);
            }
            activity()->causedBy($actor)->event('customer_shipping_rate_saved')->withProperties([
                'province_uuid' => $province, 'municipality_uuid' => $municipality, 'amount' => $data['amount'],
                'action' => $data['action'] ?? 'save',
            ])->log('Tarif de livraison client enregistré.');
        }, 3);
    }
}
