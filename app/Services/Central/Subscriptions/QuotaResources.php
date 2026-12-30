<?php

namespace App\Services\Central\Subscriptions;

use App\Enums\Central\Deployments\StatusEnum as DeploymentStatus;
use App\Enums\Central\Features\PeriodEnum;
use App\Enums\Central\Features\QuotaScopeEnum;
use App\Enums\Central\Features\ValueTypeEnum;
use App\Enums\Central\Tenants\StatusEnum as ShopStatus;
use App\Enums\Tenant\Products\PublicationStatusEnum;
use App\Enums\Tenant\Users\MembershipStatusEnum;
use App\Models\Central\Deployments\TenantSchemaDeployment;
use App\Models\Central\Features\Feature;
use App\Models\Central\Plans\PlanFeature;
use App\Models\Central\Shipping\ShippingCarrier;
use App\Models\Central\Tenants\Tenant;
use App\Models\Central\Users\User;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;

/**
 * @phpstan-type QuotaItem array{label: string, enabled: bool}
 * @phpstan-type QuotaGroup array{label: string, limit: int|null, items: array<string, QuotaItem>}
 * @phpstan-type QuotaRecord \stdClass&object{uuid: string, label: string, quota_disabled_at: string|null, source: string}
 */
class QuotaResources
{
    private const array FEATURES = [
        'shops' => Feature::SHOPS_CODE,
        'roles' => Feature::TEAM_CUSTOM_ROLES_CODE,
        'members' => Feature::TEAM_MEMBERS_CODE,
        'carriers' => Feature::SHIPPING_CARRIERS_CODE,
        'private_couriers' => Feature::SHIPPING_PRIVATE_COURIERS_CODE,
        'products' => 'products',
    ];

    /**
     * @param  list<string>  $selectedShops
     * @return array<string, QuotaGroup>
     */
    public function groups(User $owner, int $planId, string $stage, array $selectedShops, bool $lock = false): array
    {
        $limit = $this->limit($planId, self::FEATURES[$stage], $lock);
        $shops = $this->shops($owner, $stage === 'shops' ? null : $selectedShops, $lock);
        if ($stage === 'shops') {
            $items = [];
            foreach ($shops as $shop) {
                $items[$shop->uuid] = ['label' => $shop->shop_name, 'enabled' => $shop->status === ShopStatus::ACTIVE];
            }

            return ['owner' => ['label' => 'Boutiques', 'limit' => $limit, 'items' => $items]];
        }

        $groups = [];
        foreach ($shops as $shop) {
            [$connection, $schema] = $this->shopDatabase($owner, $shop, $lock);
            $items = [];
            foreach ($this->records($connection, $schema, $stage, $lock) as $uuid => $rows) {
                $items[$uuid] = ['label' => $rows[0]->label, 'enabled' => collect($rows)->contains(fn ($row) => $row->quota_disabled_at === null)];
            }
            $groups[$shop->uuid] = ['label' => $shop->shop_name, 'limit' => $limit, 'items' => $items];
        }

        return $groups;
    }

    /**
     * Groups come from the final locked inventory. A missing group keeps its current state.
     *
     * @param  array<string, QuotaGroup>  $groups
     * @param  array<string, list<string>>  $choices
     */
    public function apply(User $owner, string $stage, array $groups, array $choices): void
    {
        $central = $owner->getConnection();
        if ($central->transactionLevel() < 1) {
            throw new LogicException('Quota writes require the central transaction.');
        }
        foreach ($choices as $key => $selection) {
            $group = $groups[$key] ?? null;
            if ($group === null || count($selection) !== count(array_unique($selection))
                || array_diff($selection, array_keys($group['items'])) !== []
                || ($group['limit'] !== null && count($selection) > $group['limit'])) {
                throw ValidationException::withMessages(['selection' => 'Choix invalide ou plafond dépassé.']);
            }
            $kept = array_flip($selection);
            if ($stage === 'shops') {
                foreach ($this->shops($owner, array_keys($group['items']), true) as $shop) {
                    $status = isset($kept[$shop->uuid]) ? ShopStatus::ACTIVE : ShopStatus::OVER_QUOTA;
                    if ($shop->status !== $status) {
                        $before = $shop->status;
                        $shop->status = $status;
                        $shop->over_quota_since_at = $status === ShopStatus::ACTIVE ? null : now();
                        $shop->save();
                        activity('central')->causedBy($owner)->performedOn($shop)->event('tenant_quota_rebalanced')
                            ->withProperties(['before' => ['status' => $before->value], 'after' => ['status' => $status->value]])
                            ->log('Choix des boutiques actives sous quota mis à jour.');
                    }
                }

                continue;
            }
            $shop = $this->shops($owner, [$key], true)->sole();
            [$connection, $schema] = $this->shopDatabase($owner, $shop, true);
            $records = $this->records($connection, $schema, $stage, true);
            if (array_keys($records) !== array_keys($group['items'])) {
                throw ValidationException::withMessages(['selection' => 'Les éléments disponibles ont changé.']);
            }
            $changes = [];
            foreach ($records as $uuid => $rows) {
                $enabled = isset($kept[$uuid]);
                foreach ($rows as $row) {
                    $wasEnabled = $stage === 'carriers' ? (bool) $row->is_active : $row->quota_disabled_at === null;
                    if ($enabled !== $wasEnabled) {
                        if ($stage === 'private_couriers' && ! $enabled
                            && $connection->table($schema.'.shipments')->where('provider_id', $row->id)
                                ->whereNotIn('status', [6, 8, 9, 10])->exists()) {
                            throw ValidationException::withMessages([
                                'selection' => 'Terminez ou réattribuez les colis actifs avant de mettre un livreur hors quota.',
                            ]);
                        }
                        $changes[$row->source][(int) $enabled][] = $row->uuid;
                    }
                }
            }
            foreach ($changes as $table => $states) {
                foreach ($states as $enabled => $uuids) {
                    $attributes = $stage === 'carriers'
                        ? ['is_active' => (bool) $enabled, 'updated_at' => now()]
                        : ['quota_disabled_at' => $enabled ? null : now(), 'updated_at' => now()];
                    $connection->table($schema.'.'.$table)->whereIn('uuid', $uuids)->update($attributes);
                }
            }
        }
    }

    /**
     * @param  list<string>  $selectedShops
     */
    public function clamp(User $owner, int $planId, array $selectedShops): void
    {
        $limit = $this->limit($planId, Feature::CART_LIFETIME_CODE, true);
        if ($limit === null) {
            return;
        }
        foreach ($this->shops($owner, $selectedShops, true) as $shop) {
            [$connection, $schema] = $this->shopDatabase($owner, $shop, true);
            $connection->table($schema.'.shop')->where('singleton', 1)->where('cart_lifetime_days', '>', $limit)
                ->update(['cart_lifetime_days' => $limit, 'updated_at' => now()]);
        }
    }

    private function limit(int $planId, string $code, bool $lock): ?int
    {
        $feature = Feature::where('code', $code)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if ($feature === null && $code === 'products') {
            return null;
        }
        if ($feature === null && in_array($code, [Feature::SHIPPING_CARRIERS_CODE, Feature::SHIPPING_PRIVATE_COURIERS_CODE], true)) {
            return null;
        }
        if ($feature === null || ! $feature->is_active) {
            return $code === Feature::CART_LIFETIME_CODE ? null : 0;
        }
        $scope = $code === Feature::SHOPS_CODE ? QuotaScopeEnum::OWNER : QuotaScopeEnum::TENANT;
        if ($feature->value_type !== ValueTypeEnum::QUANTITY || $feature->quota_scope !== $scope || $feature->period !== PeriodEnum::LIFETIME) {
            throw new RuntimeException('Invalid quota entitlement configuration.');
        }
        $grant = PlanFeature::where('plan_id', $planId)->where('feature_id', $feature->id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if ($grant === null && in_array($code, [Feature::SHIPPING_CARRIERS_CODE, Feature::SHIPPING_PRIVATE_COURIERS_CODE], true)) {
            return null;
        }
        if ($grant === null || ! $grant->is_active) {
            return $code === Feature::CART_LIFETIME_CODE ? null : 0;
        }

        return $grant->limit;
    }

    /**
     * @param  list<string>|null  $uuids
     * @return Collection<int, Tenant>
     */
    private function shops(User $owner, ?array $uuids, bool $lock): Collection
    {
        $openDeployments = TenantSchemaDeployment::select('tenant_id')
            ->whereIn('status', [DeploymentStatus::PENDING, DeploymentStatus::RUNNING]);
        $shops = Tenant::where('user_id', $owner->id)->whereIn('status', [ShopStatus::ACTIVE, ShopStatus::OVER_QUOTA])
            ->whereNotNull('provisioned_at')->where('schema_version', '<>', '')
            ->whereNotIn('id', $openDeployments)->when($uuids !== null, fn ($q) => $q->whereIn('uuid', $uuids))
            ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        if ($uuids !== null && $shops->count() !== count($uuids)) {
            throw ValidationException::withMessages(['selection' => 'Une boutique sélectionnée est indisponible.']);
        }

        return $shops->toBase()->map(function ($shop): Tenant {
            if (! $shop instanceof Tenant) {
                throw new LogicException('Unexpected quota tenant model.');
            }

            return $shop;
        });
    }

    /**
     * Read the real configured writer to distinguish same-named schemas on different hosts.
     *
     * @return array{Connection, string}
     */
    private function shopDatabase(User $owner, Tenant $shop, bool $lock): array
    {
        $central = $owner->getConnection();
        $database = $shop->database();
        $schema = $database->getName();
        if (! is_string($schema) || ! preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $schema)
            || $schema === $central->getDatabaseName() || $central->getDriverName() !== 'mysql') {
            throw new RuntimeException('Invalid tenant database identity.');
        }
        $config = $database->connection();
        if ($config['driver'] !== 'mysql') {
            throw new RuntimeException('MySQL tenant connection required.');
        }
        $local = app(ConnectionFactory::class)->make($config);
        $connection = $local;
        if ($lock) {
            if ($central->transactionLevel() < 1) {
                throw new LogicException('A central transaction is required.');
            }
            try {
                $identity = $local->selectOne('select @@server_uuid as server_id, database() as db_name', [], false);
                $server = $central->scalar('select @@server_uuid', [], false);
                if ($identity->server_id !== $server || $identity->db_name !== $schema) {
                    throw new RuntimeException('The tenant is on another database server.');
                }
            } finally {
                $local->disconnect();
            }
            $connection = $central;
            $tables = ['shop', 'roles', 'users', 'team_invitations', 'products', 'shop_carriers', 'shipping_providers', 'shipments'];
            $transactional = $central->table('information_schema.tables')->where('table_schema', $schema)
                ->whereIn('table_name', $tables)->where('engine', 'InnoDB')->count();
            if ($transactional !== count($tables)) {
                throw new RuntimeException('Missing transactional tenant tables.');
            }
        }
        $profile = $connection->table($schema.'.shop')->useWritePdo()->where('singleton', 1)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first(['tenant_uuid']);
        $ownerRow = $connection->table($schema.'.users')->useWritePdo()->where('central_user_uuid', $owner->uuid)
            ->whereNull('deleted_at')->when($lock, fn ($q) => $q->lockForUpdate())->first(['id']);
        if ($profile?->tenant_uuid !== $shop->uuid || $ownerRow === null) {
            throw new RuntimeException('Unexpected tenant or owner in the shop database.');
        }

        return [$connection, $schema];
    }

    /**
     * One selectable seat per normalized email, including every invitation sharing that seat.
     *
     * @return array<string, non-empty-list<QuotaRecord>>
     */
    private function records(Connection $connection, string $schema, string $stage, bool $lock): array
    {
        $query = fn (string $table) => $connection->table($schema.'.'.$table)->useWritePdo()->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate());
        $rows = match ($stage) {
            'roles' => ['roles' => $query('roles')->where('guard_name', 'tenant')->where('is_system', false)
                ->where('is_protected', false)->where('is_super_admin', false)->get(['uuid', 'label', 'quota_disabled_at'])],
            'products' => ['products' => $query('products')->whereNull('deleted_at')->where('status', '<>', PublicationStatusEnum::ARCHIVED->value)
                ->get(['uuid', 'name as label', 'quota_disabled_at'])],
            'members' => [
                'users' => $query('users')->whereNull('deleted_at')->whereNull('central_user_uuid')
                    ->where('membership_status', '<>', MembershipStatusEnum::REVOKED->value)->get(['uuid', 'email as label', 'quota_disabled_at']),
                'team_invitations' => $query('team_invitations')->whereNull('accepted_at')->whereNull('revoked_at')
                    ->where('expires_at', '>', now())->get(['uuid', 'email as label', 'quota_disabled_at']),
            ],
            'carriers' => ['shop_carriers' => $query('shop_carriers')->get(['uuid', 'carrier_uuid', 'is_active'])],
            'private_couriers' => ['shipping_providers' => $query('shipping_providers')->whereIn('type', [2, 3])
                ->whereNull('deleted_at')->get(['id', 'uuid', 'name as label', 'quota_disabled_at'])],
            default => throw new LogicException('Unknown quota stage.'),
        };

        if ($stage === 'carriers') {
            $names = ShippingCarrier::withTrashed()
                ->whereIn('uuid', collect($rows['shop_carriers'])->pluck('carrier_uuid'))
                ->pluck('name', 'uuid');
            foreach ($rows['shop_carriers'] as $row) {
                $row->label = $names->get($row->carrier_uuid, 'Transporteur indisponible');
                $row->quota_disabled_at = $row->is_active ? null : 'inactive';
            }
        }

        $result = [];
        $seats = [];
        foreach ($rows as $table => $entries) {
            foreach ($entries as $row) {
                $row->source = $table;
                $key = $row->uuid;
                if ($stage === 'members') {
                    $key = $seats[mb_strtolower(trim($row->label))] ??= $key;
                }
                $result[$key][] = $row;
            }
        }

        /** @var array<string, non-empty-list<QuotaRecord>> $result */
        return $result;
    }
}
