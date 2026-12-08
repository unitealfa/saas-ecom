<?php

namespace App\Services;

use App\Models\Central\Tenants\Tenant;
use Closure;
use Illuminate\Database\MySqlConnection;
use RuntimeException;

final class ReferenceCacheMySqlConnection extends MySqlConnection
{
    private const array CENTRAL = [
        'countries' => ['countries', 'geography'],
        'geographic_areas' => ['geography', 'carrier-mappings', 'pickup-points'],
        'shipping_carriers' => ['carriers', 'carrier-mappings', 'pickup-points'],
        'carrier_geo_mappings' => ['carrier-mappings'],
        'pickup_points' => ['pickup-points'],
        'plans' => ['plans'],
        'plan_features' => ['plans'],
        'features' => ['plans'],
    ];

    private const array SHOP = ['shop', 'shop_addresses', 'media'];

    /** @var array<string, string> */
    private array $referenceWriters = [];

    /** @param array<array-key, mixed> $bindings */
    protected function run($query, $bindings, Closure $callback): mixed
    {
        if (! ReferenceCacheGeneration::enabled() || $this->pretending() || (preg_match('/\A\s*select\b/i', $query) && ! str_contains($query, ';'))) {
            return parent::run($query, $bindings, $callback);
        }

        $tenant = null;
        if ($this->getName() === 'tenant') {
            $activeTenant = tenancy()->tenant;
            if ($activeTenant !== null) {
                if (! $activeTenant instanceof Tenant) {
                    throw new RuntimeException('Unexpected reference cache tenant model.');
                }
                $tenant = $activeTenant->uuid;
            }
        }
        $catalogs = $this->catalogsFor($query, $tenant);
        if ($catalogs === []) {
            return parent::run($query, $bindings, $callback);
        }

        // Keep the durable write fence even when the projection itself is stored in Redis.
        $cache = ReferenceCacheGeneration::shared();
        $transaction = $this->transactionLevel() > 0;
        $markers = [];
        foreach ($catalogs as $catalog) {
            $identity = ReferenceCacheGeneration::scope($this, $catalog, $tenant);
            if ($identity === null) {
                throw new RuntimeException('Reference cache database identity unavailable.');
            }
            if ($transaction && isset($this->referenceWriters[$identity])) {
                continue;
            }
            $token = $cache->begin($identity);
            if ($token === null) {
                foreach ($markers as $marked => $owned) {
                    $cache->finish($marked, $owned);
                }
                throw new RuntimeException('Reference cache write marker unavailable. Disable validated cache on all processes before retrying.');
            }
            $markers[$identity] = $token;
        }

        if ($transaction) {
            $this->referenceWriters += $markers;
        }

        // Unknown autocommit outcomes leave the marker in place.
        $result = parent::run($query, $bindings, $callback);
        if (! $transaction) {
            foreach ($markers as $identity => $token) {
                $cache->finish($identity, $token);
            }
        }

        return $result;
    }

    /** @return array<array-key, mixed>|null */
    protected function fireConnectionEvent($event): mixed
    {
        if ($this->transactionLevel() === 0 && in_array($event, ['committed', 'rollingBack'], true) && $this->referenceWriters !== []) {
            $cache = ReferenceCacheGeneration::shared();
            foreach ($this->referenceWriters as $identity => $token) {
                $cache->finish($identity, $token);
            }
            $this->referenceWriters = [];
        }

        return parent::fireConnectionEvent($event);
    }

    /** @return list<string> */
    private function catalogsFor(string $query, ?string $tenant): array
    {
        if ($this->getName() === 'tenant') {
            if (preg_match('/\bcategories\b/i', $query)) {
                if ($tenant === null || $tenant === '') {
                    throw new RuntimeException('Reference cache tenant identity unavailable.');
                }

                return ['categories'];
            }
            foreach (self::SHOP as $table) {
                if (preg_match('/\b'.$table.'\b/i', $query)) {
                    if ($tenant === null || $tenant === '') {
                        throw new RuntimeException('Reference cache tenant identity unavailable.');
                    }

                    return ['shop-profile'];
                }
            }

            return [];
        }

        if ($this->getName() !== config('tenancy.database.central_connection')
            || $this->getDatabaseName() !== config('database.connections.'.config('tenancy.database.central_connection').'.database')) {
            return [];
        }

        $catalogs = [];
        foreach (self::CENTRAL as $table => $affected) {
            if (preg_match('/\b'.$table.'\b/i', $query)) {
                $catalogs = [...$catalogs, ...$affected];
            }
        }

        return array_values(array_unique($catalogs));
    }
}
