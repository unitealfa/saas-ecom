<?php

namespace App\Services\Central\Deployments;

use App\Models\Central\Deployments\TenantSchemaDeployment;
use App\Models\Central\Tenants\Tenant;
use App\Services\Central\Tenants\TenantDatabaseName;
use App\Services\Central\Tenants\TenantSchemaVersions;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use LogicException;

final class DevMigrationInventory
{
    public function __construct(private readonly TenantSchemaVersions $versions, private readonly TenantDatabaseName $names) {}

    /** @return array<string, mixed> */
    public function inspect(): array
    {
        if (config('tenancy.isolation_mode') !== 'dev' || tenancy()->initialized) {
            throw new LogicException('Inventaire réservé au contexte central DEV.');
        }
        $connection = DB::connection(config('tenancy.database.central_connection'));
        if ($connection->getDriverName() !== 'mysql' || $connection->getConfig('host') !== 'mysql'
            || $connection->getConfig('url') || $connection->getConfig('unix_socket')) {
            throw new LogicException('Connexion MySQL DEV non vérifiée.');
        }
        $identity = $connection->selectOne('SELECT DATABASE() AS db, @@server_uuid AS server_uuid');
        $central = $this->identifier((string) ($identity->db ?? ''));
        if ($central !== $connection->getDatabaseName() || empty($identity->server_uuid)) {
            throw new LogicException('Identité MySQL centrale invalide.');
        }
        $available = array_column($connection->select('SELECT SCHEMA_NAME AS schema_name FROM information_schema.schemata'), 'schema_name');

        if (! in_array($central, $available, true)) {
            throw new LogicException('Inventaire des bases MySQL incomplet ou non fiable.');
        }
        $centralFiles = $this->hashes(glob(database_path('migrations/central/*.php')) ?: []);
        $tenantFiles = $this->hashes($this->versions->files());
        $result = ['version' => 1, 'source' => 'code_present_dans_image', 'server_uuid' => $identity->server_uuid,
            'hashes_are_application_proof' => false, 'orphan_visibility' => 'visible_schemas_only',
            'central' => $this->database($connection, $central, $centralFiles), 'tenants' => [], 'orphans' => []];
        $used = [$central];
        foreach (Tenant::withTrashed()->orderBy('id')->get() as $tenant) {
            if (! $tenant instanceof Tenant) {
                throw new LogicException('Unexpected tenant model in DEV inventory.');
            }
            $database = $tenant->database();
            $name = $this->identifier((string) $database->getName());
            $config = $database->connection();
            foreach (['driver', 'host', 'port', 'unix_socket', 'url'] as $key) {
                if (($config[$key] ?? null) !== ($connection->getConfig($key) ?? null)) {
                    throw new LogicException('Serveur tenant différent de la connexion centrale.');
                }
            }
            if ($name !== ($this->names)($tenant) || in_array($name, $used, true)) {
                throw new LogicException('Identité de base tenant invalide ou dupliquée.');
            }
            $used[] = $name;
            $entry = ['tenant_uuid' => $tenant->uuid, 'database' => $name, 'schema_version' => $tenant->schema_version,
                'archived' => $tenant->trashed(), 'exists' => in_array($name, $available, true), 'divergences' => []];
            if ($entry['exists']) {
                $entry += $this->database($connection, $name, $tenantFiles);
                if (! $this->tableExists($connection, $name, 'shop')) {
                    $entry['divergences'][] = 'shop_table_missing_or_not_visible';
                } elseif ($connection->table($name.'.shop')->where('singleton', 1)->value('tenant_uuid') !== $tenant->uuid) {
                    $entry['divergences'][] = 'tenant_uuid_mismatch';
                }
                $last = empty($entry['applied']) ? null : end($entry['applied']);
                if ($last !== $tenant->schema_version) {
                    $entry['divergences'][] = 'schema_version_mismatch';
                }
            } else {
                $entry['divergences'][] = 'database_missing_or_not_visible';
            }
            $entry['open_deployments'] = TenantSchemaDeployment::where('tenant_id', $tenant->id)
                ->whereIn('status', [1, 2])->count();
            $result['tenants'][] = $entry;
        }
        $prefix = (string) config('tenancy.database.prefix');
        foreach ($available as $name) {
            if ($prefix !== '' && str_starts_with($name, $prefix) && ! in_array($name, $used, true)) {
                $result['orphans'][] = $name;
            }
        }

        return $result;
    }

    /**
     * @param  list<string>  $files
     * @return array<string, string>
     */
    private function hashes(array $files): array
    {
        $hashes = [];
        foreach ($files as $file) {
            if (is_link($file) || ! is_file($file) || ! is_readable($file)) {
                throw new LogicException('Fichier de migration non fiable.');
            }
            $hash = hash_file('sha256', $file);
            if ($hash === false) {
                throw new LogicException('Migration file hash unavailable.');
            }
            $hashes[pathinfo($file, PATHINFO_FILENAME)] = $hash;
        }
        ksort($hashes);

        return $hashes;
    }

    /**
     * @param  array<string, string>  $files
     * @return array<string, mixed>
     */
    private function database(Connection $connection, string $name, array $files): array
    {
        if (! $this->tableExists($connection, $name, 'migrations')) {
            return ['database' => $name, 'applied' => null, 'pending' => null, 'unknown' => null,
                'current_sha256' => $files, 'historical_hashes' => 'unverified', 'migration_table' => 'missing_or_not_visible'];
        }
        $applied = $connection->table($name.'.migrations')->orderBy('migration')->pluck('migration')->all();

        return ['database' => $name, 'applied' => $applied, 'pending' => array_values(array_diff(array_keys($files), $applied)),
            'unknown' => array_values(array_diff($applied, array_keys($files))), 'current_sha256' => $files,
            'historical_hashes' => 'unverified'];
    }

    private function tableExists(Connection $connection, string $schema, string $table): bool
    {
        return $connection->table('information_schema.tables')->where('table_schema', $schema)
            ->where('table_name', $table)->exists();
    }

    private function identifier(string $name): string
    {
        if (! preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D', $name)) {
            throw new LogicException('Nom de base non sûr.');
        }

        return $name;
    }
}
