<?php

namespace App\Services\Central\Shipping;

use App\Enums\Central\Geography\GeoZoneTypeEnum;
use App\Models\Central\Shipping\ShippingRate;
use App\Services\ReferenceCacheGeneration;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\Repository;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

final class ShippingRateCatalog
{
    private const int TTL = 43200;

    public function __construct(private readonly CacheManager $cache) {}

    /** @return list<array{service:string,delivery_mode:string,amount:string,currency:string,province_uuid:string,province:string}> */
    public function forCarrier(string $carrierUuid, ?string $provinceUuid = null): array
    {
        $read = function () use ($carrierUuid, $provinceUuid): array {
            $rows = $this->connection()->table('shipping_rates as rates')
                ->join('shipping_carriers as carriers', 'carriers.id', '=', 'rates.carrier_id')
                ->join('geographic_areas as areas', 'areas.id', '=', 'rates.geographic_area_id')
                ->where('carriers.uuid', $carrierUuid)->whereNull('carriers.deleted_at')->where('carriers.is_active', true)
                ->whereNull('areas.deleted_at')->where('areas.is_active', true)
                ->where('areas.type', GeoZoneTypeEnum::PROVINCE->value)->where('rates.is_active', true)
                ->when($provinceUuid !== null, fn ($query) => $query->where('areas.uuid', $provinceUuid))
                ->orderBy('areas.code')->orderBy('rates.service')->orderBy('rates.delivery_mode')
                ->get(['rates.service', 'rates.delivery_mode', 'rates.amount', 'rates.currency', 'areas.uuid as province_uuid', 'areas.name_fr as province']);

            return $rows->map(static fn (object $row): array => [
                'service' => (string) $row->service,
                'delivery_mode' => (string) $row->delivery_mode,
                'amount' => (string) $row->amount,
                'currency' => (string) $row->currency,
                'province_uuid' => (string) $row->province_uuid,
                'province' => (string) $row->province,
            ])->all();
        };
        $store = $this->store();
        $key = hash('sha256', json_encode([
            $store->get('version', 'initial'), $carrierUuid, $provinceUuid,
        ], JSON_THROW_ON_ERROR));
        $cached = ReferenceCacheGeneration::catalog($this->connection(), 'shipping-rates', $key, $read,
            fn (): array => $store->remember($key, self::TTL, $read));

        return array_values(array_filter($cached, static fn (mixed $row): bool => is_array($row)
            && is_string($row['service'] ?? null) && is_string($row['delivery_mode'] ?? null)
            && is_string($row['amount'] ?? null) && is_string($row['currency'] ?? null)
            && is_string($row['province_uuid'] ?? null) && is_string($row['province'] ?? null)));
    }

    public function invalidate(): void
    {
        $this->store()->forever('version', (string) Str::uuid());
    }

    private function store(): Repository
    {
        $connection = $this->connection();
        $identity = hash('sha256', json_encode([
            $connection->getConfig('host'), $connection->getConfig('port'), $connection->getDatabaseName(),
        ], JSON_THROW_ON_ERROR));

        return $this->cache->build([
            'driver' => 'file',
            'path' => base_path('storage/framework/cache/central-shipping-rates/'.$identity),
        ]);
    }

    private function connection(): Connection
    {
        return (new ShippingRate)->getConnection();
    }
}
