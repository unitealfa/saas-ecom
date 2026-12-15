<?php

use App\Models\Central\Deployments\TenantSchemaDeployment;
use App\Models\Central\Tenants\Tenant;
use App\Services\Central\Deployments\DevMigrationInventory;
use App\Services\Central\Tenants\TenantSchemaVersions;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Stancl\Tenancy\Events\TenantCreated;
use Tests\TestCase;

test('DEV migration inventory refuses other isolation modes without querying databases', function (): void {
    config(['tenancy.isolation_mode' => 'stable']);
    DB::shouldReceive('connection')->never();

    expect(fn () => app(DevMigrationInventory::class)->inspect())->toThrow(LogicException::class);
});

test('DEV migration inventory fails closed when the MySQL endpoint is not verified', function (): void {
    config(['tenancy.isolation_mode' => 'dev', 'tenancy.database.central_connection' => 'mysql',
        'database.connections.mysql.host' => '127.0.0.1']);

    expect(fn () => app(DevMigrationInventory::class)->inspect())->toThrow(LogicException::class);
});

test('DEV inventory reports actual isolated tenant migrations and never writes', function (): void {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    Event::fake([TenantCreated::class]);
    $real = DB::connection('mysql');
    $host = $real->getConfig('host');
    $prefix = config('tenancy.database.prefix');
    expect($host)->toBeIn(['127.0.0.1', 'localhost', '::1'])
        ->and($prefix)->toMatch('/^aydra_test_[a-f0-9]{12}_boutique_$/');
    $shops = Tenant::factory()->count(3)->create();
    $shops[1]->delete();
    $orphan = Tenant::factory()->make()->forceFill(['uuid' => (string) Str::uuid()]);
    $created = [];
    try {
        foreach ([$shops[0], $shops[1], $orphan] as $shop) {
            $name = $shop->database()->getName();
            expect($name)->toStartWith($prefix);
            $shop->database()->manager()->createDatabase($shop);
            $created[] = $name;
            $real->statement("CREATE TABLE `{$name}`.`migrations` (id INT AUTO_INCREMENT PRIMARY KEY, migration VARCHAR(255) NOT NULL, batch INT NOT NULL)");
            $real->statement("CREATE TABLE `{$name}`.`shop` (singleton INT NOT NULL, tenant_uuid CHAR(36) NOT NULL)");
            $real->table($name.'.shop')->insert(['singleton' => 1, 'tenant_uuid' => $shop->uuid]);
        }
        $first = $shops[0]->database()->getName();
        $second = $shops[1]->database()->getName();
        $files = app(TenantSchemaVersions::class)->files();
        $known = pathinfo($files[0], PATHINFO_FILENAME);
        $real->table($first.'.migrations')->insert([
            ['migration' => $known, 'batch' => 1],
            ['migration' => '2099_01_01_000000_unknown', 'batch' => 2],
        ]);
        $real->table($second.'.shop')->where('singleton', 1)->update(['tenant_uuid' => (string) Str::uuid()]);
        $shops[0]->forceFill(['schema_version' => 'incorrect'])->save();
        TenantSchemaDeployment::factory()->create(['tenant_id' => $shops[0]->id, 'status' => 2]);
        $before = [$real->table('tenants')->orderBy('id')->get()->toArray(),
            $real->table('migrations')->orderBy('id')->get()->toArray(),
            $real->table($first.'.migrations')->orderBy('id')->get()->toArray(),
            $real->table($second.'.shop')->get()->toArray()];

        // Reuse the already verified isolated MySQL PDO.
        $originalConfig = config('database.connections.mysql');
        $originalMode = config('tenancy.isolation_mode');

        $config = $real->getConfig();
        $config['host'] = 'mysql';

        $proxy = new MySqlConnection(
            $real->getPdo(),
            $real->getDatabaseName(),
            '',
            $config,
        );

        $proxy->setEventDispatcher($real->getEventDispatcher());

        $manager = app('db');
        $queries = [];
        $monitor = false;

        $real->listen(function (QueryExecuted $query) use (&$queries, &$monitor): void {
            if ($monitor) {
                $queries[] = $query->sql;
            }
        });

        try {
            config([
                'tenancy.isolation_mode' => 'dev',
                'database.connections.mysql' => $config,
            ]);

            DB::partialMock()->shouldReceive('connection')
                ->with('mysql')->andReturn($proxy);

            $monitor = true;

            $result = app(DevMigrationInventory::class)->inspect();
        } finally {
            $monitor = false;

            config([
                'tenancy.isolation_mode' => $originalMode,
                'database.connections.mysql' => $originalConfig,
            ]);

            DB::swap($manager);
        }
        expect($queries)->not->toBeEmpty();
        foreach ($queries as $sql) {
            expect(ltrim(strtolower($sql)))->toStartWith('select');
        }
        $entries = collect($result['tenants'])->keyBy('tenant_uuid');
        expect($result['version'])->toBe(1)->and($result['hashes_are_application_proof'])->toBeFalse()
            ->and($result['central']['applied'])->not->toBeEmpty()
            ->and($result['central']['historical_hashes'])->toBe('unverified')
            ->and($entries[$shops[0]->uuid]['applied'])->toContain($known, '2099_01_01_000000_unknown')
            ->and($entries[$shops[0]->uuid]['pending'])->not->toBeEmpty()
            ->and($entries[$shops[0]->uuid]['unknown'])->toContain('2099_01_01_000000_unknown')
            ->and($entries[$shops[0]->uuid]['current_sha256'][$known])->toBe(hash_file('sha256', $files[0]))
            ->and($entries[$shops[0]->uuid]['historical_hashes'])->toBe('unverified')
            ->and($entries[$shops[0]->uuid]['divergences'])->toContain('schema_version_mismatch')
            ->and($entries[$shops[0]->uuid]['open_deployments'])->toBe(1)
            ->and($entries[$shops[1]->uuid]['archived'])->toBeTrue()
            ->and($entries[$shops[1]->uuid]['divergences'])->toContain('tenant_uuid_mismatch')
            ->and($entries[$shops[2]->uuid]['divergences'])->toContain('database_missing_or_not_visible')
            ->and($result['orphans'])->toContain($orphan->database()->getName());
        expect([$real->table('tenants')->orderBy('id')->get()->toArray(),
            $real->table('migrations')->orderBy('id')->get()->toArray(),
            $real->table($first.'.migrations')->orderBy('id')->get()->toArray(),
            $real->table($second.'.shop')->get()->toArray()])->toEqual($before);
    } finally {
        foreach ($created as $name) {
            TestCase::dropIsolatedMysqlDatabase($name);
        }
    }
});
