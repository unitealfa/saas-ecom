<?php

namespace App\Services\Tenant\Shipping;

use App\Enums\Central\Geography\GeoZoneTypeEnum;
use App\Models\Central\Geography\GeographicArea;
use App\Models\Central\Shipping\ShippingCarrier;
use App\Models\Tenant\Shipping\CustomerShippingRate;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use App\Services\Central\Geography\GeographyCatalog;
use App\Services\Central\Shipping\ShippingCarrierCatalog;
use App\Services\Central\Shipping\ShippingRateCatalog;
use App\Services\Tenant\Authorization\TenantQuotaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CustomerShippingRates
{
    public function __construct(private readonly GeographyCatalog $geography,
        private readonly ShippingCarrierCatalog $carriers, private readonly ShippingRateCatalog $rates,
        private readonly TenantQuotaService $quotas) {}

    /** @return list<array{uuid:string,code:string,name:string,selected:bool}> */
    public function carrierOptions(): array
    {
        abort_unless(tenancy()->initialized, 403);
        $selected = DB::connection('tenant')->table('shop_carriers')->where('is_active', true)->pluck('carrier_uuid')->all();

        return array_map(static fn (array $carrier): array => [
            ...$carrier, 'selected' => in_array($carrier['uuid'], $selected, true),
        ], $this->carriers->active());
    }

    /** @return list<array{uuid:string,code:string,name:string,selected:bool}> */
    public function enabledCarriers(): array
    {
        return array_values(array_filter($this->carrierOptions(), static fn (array $carrier): bool => $carrier['selected']));
    }

    public function shopDeliveryAvailable(?string $provinceUuid = null): bool
    {
        abort_unless(tenancy()->initialized, 403);

        return DB::connection('tenant')->table('shipping_rates')->where('record_type', 1)
            ->where('delivery_mode', 1)->where('service_type', 1)->where('is_active', true)->whereNull('deleted_at')
            ->when($provinceUuid !== null, fn ($query) => $query->where('province_uuid', $provinceUuid))->exists();
    }

    /** @return array{service:string,delivery_mode:string,amount:string,currency:string,province_uuid:string,municipality_uuid:?string,scope:string}|null */
    public function shopDeliveryRate(string $provinceUuid, string $municipalityUuid): ?array
    {
        abort_unless(tenancy()->initialized, 403);
        if (! $this->geography->belongsTo($municipalityUuid, $provinceUuid)) {
            return null;
        }

        $rate = DB::connection('tenant')->table('shipping_rates')->where('record_type', 1)
            ->where('delivery_mode', 1)->where('service_type', 1)->where('is_active', true)->whereNull('deleted_at')
            ->where('province_uuid', $provinceUuid)
            ->where(fn ($query) => $query->where('municipality_uuid', $municipalityUuid)->orWhereNull('municipality_uuid'))
            ->orderByRaw('municipality_uuid IS NULL')->first(['uuid', 'amount', 'province_uuid', 'municipality_uuid']);
        if ($rate === null) {
            return null;
        }

        return [
            'service' => 'delivery', 'delivery_mode' => 'home', 'amount' => (string) $rate->amount,
            'currency' => (string) Shop::sole()->currency, 'province_uuid' => (string) $rate->province_uuid,
            'municipality_uuid' => $rate->municipality_uuid === null ? null : (string) $rate->municipality_uuid,
            'scope' => $rate->municipality_uuid === null ? 'province' : 'municipality',
        ];
    }

    /** @return array{type:string,uuid:?string,code:?string,name:string,rate:?array} */
    public function checkoutSelection(string $source, ?string $carrierUuid, string $provinceUuid,
        string $municipalityUuid, int $deliveryMode): array
    {
        abort_unless(tenancy()->initialized, 403);
        if ($source === 'shop') {
            if ($deliveryMode !== 1) {
                throw ValidationException::withMessages(['delivery_mode' => 'La livraison par la boutique est disponible à domicile uniquement.']);
            }
            $rate = $this->shopDeliveryRate($provinceUuid, $municipalityUuid);
            if ($rate === null) {
                throw ValidationException::withMessages(['delivery_source' => 'Aucun tarif de livraison de la boutique n’est configuré pour cette commune.']);
            }

            return ['type' => 'shop_delivery', 'uuid' => null, 'code' => null,
                'name' => Shop::sole()->shop_name, 'rate' => $rate];
        }
        if ($source !== 'carrier' || $carrierUuid === null) {
            throw ValidationException::withMessages(['carrier_uuid' => 'Choisissez un transporteur actif de cette boutique.']);
        }

        return ['type' => 'carrier', ...$this->checkoutCarrier($carrierUuid, $provinceUuid, $deliveryMode)];
    }

    /** @param list<string> $uuids */
    public function saveCarrierSelection(User $actor, array $uuids): void
    {
        abort_unless(tenancy()->initialized, 403);
        $uuids = array_values(array_unique(array_map(static fn (string $uuid): string => Str::lower($uuid), $uuids)));
        $active = ShippingCarrier::query()->active()->whereIn('uuid', $uuids)->get(['uuid']);
        if ($active->count() !== count($uuids)) {
            throw ValidationException::withMessages(['carriers' => 'Un transporteur sélectionné est devenu indisponible. Actualisez la page.']);
        }

        DB::connection('tenant')->transaction(function () use ($actor, $uuids): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('update', CustomerShippingRate::class);
            $active = ShippingCarrier::query()->active()->whereIn('uuid', $uuids)->get(['uuid']);
            if ($active->count() !== count($uuids)) {
                throw ValidationException::withMessages(['carriers' => 'Un transporteur sélectionné est devenu indisponible. Actualisez la page.']);
            }
            $this->quotas->assertCanSelectCarriers(count($uuids));

            $db = DB::connection('tenant');
            $existing = $db->table('shop_carriers')->lockForUpdate()->get()->keyBy('carrier_uuid');
            foreach ($existing as $uuid => $choice) {
                $enabled = in_array($uuid, $uuids, true);
                if ((bool) $choice->is_active !== $enabled) {
                    $db->table('shop_carriers')->where('id', $choice->id)->update(['is_active' => $enabled, 'updated_at' => now()]);
                }
            }
            foreach ($uuids as $uuid) {
                if (! $existing->has($uuid)) {
                    $db->table('shop_carriers')->insert([
                        'uuid' => (string) Str::uuid(), 'carrier_uuid' => $uuid, 'created_by_id' => $actor->id,
                        'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
            activity()->causedBy($actor)->event('shop_shipping_carriers_updated')->withProperties([
                'carrier_uuids' => $uuids,
            ])->log('Transporteurs utilisés par la boutique modifiés.');
        }, 3);
    }

    /** @return array{uuid:string,code:string,name:string,rate:?array{service:string,delivery_mode:string,amount:string,currency:string,province_uuid:string,province:string}} */
    public function checkoutCarrier(string $uuid, string $provinceUuid, int $deliveryMode): array
    {
        abort_unless(tenancy()->initialized, 403);
        $selected = DB::connection('tenant')->table('shop_carriers')->where('carrier_uuid', $uuid)->where('is_active', true)->exists();
        $carrier = ShippingCarrier::query()->active()->where('uuid', $uuid)->first(['uuid', 'code', 'name']);
        if (! $selected || $carrier === null) {
            throw ValidationException::withMessages(['carrier_uuid' => 'Choisissez un transporteur actif de cette boutique.']);
        }
        $mode = $deliveryMode === 1 ? 'home' : 'office';
        $rate = collect($this->rates->forCarrier($uuid, $provinceUuid))
            ->first(fn (array $row): bool => $row['service'] === 'delivery' && $row['delivery_mode'] === $mode);

        return ['uuid' => $carrier->uuid, 'code' => $carrier->code, 'name' => $carrier->name, 'rate' => $rate];
    }

    public function find(string $province, string $municipality): ?string
    {
        abort_unless(tenancy()->initialized, 403);

        return $this->shopDeliveryRate($province, $municipality)['amount'] ?? null;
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
