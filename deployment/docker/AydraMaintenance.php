<?php
// Internal one-shot DEV maintenance. Never runs tenant migrations or global seeders.
if (PHP_SAPI !== 'cli' || $argc !== 3 || !in_array($argv[2], ['clone', 'dev'], true)) { exit(2); }
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
final class AydraMaintenanceRefusal extends RuntimeException {}
function need(bool $ok, string $message): void { if (!$ok) { throw new AydraMaintenanceRefusal($message); } }
function sorted(array $a): array { sort($a, SORT_STRING); return $a; }
function rows($db, string $name): array {
    need((bool)preg_match('/^(aydra|boutique_[A-Za-z0-9_-]{1,55})$/D', $name), 'database name');
    return $db->table($name.'.migrations')->orderBy('id')->get()->map(fn($r)=>(array)$r)->all();
}

// A7 qualification: no global seeder, no unreviewed source, no tenant writes.
function a7SeedBatch($db, string $conn, array $plan, array $snap, bool $repeat): array {
    $specs = json_decode(<<<'A7SPEC'
{"ActivityPermissionSeeder":{"path":"database/seeders/Central/ActivityPermissionSeeder.php","sha256":"4f4fa2f70c302b7711d736999a8a6a0af945842b70b29255b9da8d7e97c1d608","dependencies":{"app/Models/Central/Permissions/Permission.php":null,"app/Services/Central/Roles/CentralRoleCatalog.php":"ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985"},"models":[["App\\Models\\Central\\Permissions\\Permission",["name","guard_name"]]]},"BillingPermissionSeeder":{"path":"database/seeders/Central/BillingPermissionSeeder.php","sha256":"6d3e4e906540dbe1ee44f1a61f21b7f05dea97bd53b87632edf6e9427cbaf4f9","dependencies":{"app/Models/Central/Permissions/Permission.php":null,"app/Services/Central/Roles/CentralRoleCatalog.php":"ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985"},"models":[["App\\Models\\Central\\Permissions\\Permission",["name","guard_name"]]]},"CarrierMappingPermissionSeeder":{"path":"database/seeders/Central/CarrierMappingPermissionSeeder.php","sha256":"a8815c4158b3d568bda949ebda608dc9ee105179ed215fd2833b2e202bfa8925","dependencies":{"app/Models/Central/Permissions/Permission.php":null,"app/Services/Central/Roles/CentralRoleCatalog.php":"ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985"},"models":[["App\\Models\\Central\\Permissions\\Permission",["name","guard_name"]]]},"CarrierPermissionSeeder":{"path":"database/seeders/Central/CarrierPermissionSeeder.php","sha256":"c1038e885631a8488eb7cbf631eaf69a6f3bca6d749a7638e852bc38f97069f9","dependencies":{"app/Models/Central/Permissions/Permission.php":null,"app/Services/Central/Roles/CentralRoleCatalog.php":"ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985"},"models":[["App\\Models\\Central\\Permissions\\Permission",["name","guard_name"]]]},"CartLifetimeFeatureSeeder":{"path":"database/seeders/Central/CartLifetimeFeatureSeeder.php","sha256":"0711110f9c7356813148c6abb8043e0a2c7f94d48646e2cb486d6eb3c2791b54","dependencies":{"app/Enums/Central/Features/PeriodEnum.php":null,"app/Enums/Central/Features/QuotaScopeEnum.php":null,"app/Enums/Central/Features/ValueTypeEnum.php":null,"app/Models/Central/Features/Feature.php":null},"models":[["App\\Models\\Central\\Features\\Feature",["code"]]]},"CountrySeeder":{"path":"database/seeders/Central/CountrySeeder.php","sha256":"70e75c625a527d60ef15f6e9c18900016bb326c1e39a89e2b86219b780c67ee2","dependencies":{"app/Models/Central/Countries/Country.php":null},"models":[["App\\Models\\Central\\Countries\\Country",["code"]]]},"CreditNotePermissionSeeder":{"path":"database/seeders/Central/CreditNotePermissionSeeder.php","sha256":"921eeec0fcc5e7a3943a1a14a7f25582cdd218cba3e105e4baa504bb3c9492d8","dependencies":{"app/Models/Central/Permissions/Permission.php":null,"app/Services/Central/Roles/CentralRoleCatalog.php":"ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985"},"models":[["App\\Models\\Central\\Permissions\\Permission",["name","guard_name"]]]},"DashboardPermissionSeeder":{"path":"database/seeders/Central/DashboardPermissionSeeder.php","sha256":"14450070c173ecc0ae3e70c1d4447e1dbfb60019d6144382139970c5e84ca0f0","dependencies":{"app/Models/Central/Permissions/Permission.php":null,"app/Services/Central/Roles/CentralRoleCatalog.php":"ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985"},"models":[["App\\Models\\Central\\Permissions\\Permission",["name","guard_name"]]]},"DeliveryPermissionSeeder":{"path":"database/seeders/Central/DeliveryPermissionSeeder.php","sha256":"7bf08f9f507a26ac8bbbc8858ca10a2a59e860d0b0565eb6e4592bd7a02d7b6d","dependencies":{"app/Models/Central/Permissions/Permission.php":null,"app/Services/Central/Roles/CentralRoleCatalog.php":"ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985"},"models":[["App\\Models\\Central\\Permissions\\Permission",["name","guard_name"]]]},"DeploymentPermissionSeeder":{"path":"database/seeders/Central/DeploymentPermissionSeeder.php","sha256":"1553d34fc29929bd30c1998189dd4bae85bc780b2f0833a9db5c6e50363f9998","dependencies":{"app/Models/Central/Permissions/Permission.php":null,"app/Services/Central/Roles/CentralRoleCatalog.php":"ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985"},"models":[["App\\Models\\Central\\Permissions\\Permission",["name","guard_name"]]]},"DomainPermissionSeeder":{"path":"database/seeders/Central/DomainPermissionSeeder.php","sha256":"50533d03c8a00b4c533f2fc3580658b5847541b02d6d5086f32b59770b1a3f83","dependencies":{"app/Models/Central/Permissions/Permission.php":null,"app/Services/Central/Roles/CentralRoleCatalog.php":"ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985"},"models":[["App\\Models\\Central\\Permissions\\Permission",["name","guard_name"]]]},"DomainQuotaFeatureSeeder":{"path":"database/seeders/Central/DomainQuotaFeatureSeeder.php","sha256":"d3c1a121afac5065e805a0c91685703221b9455811a4fbd7c96001cbf20b04f9","dependencies":{"app/Enums/Central/Features/PeriodEnum.php":null,"app/Enums/Central/Features/QuotaScopeEnum.php":null,"app/Enums/Central/Features/ValueTypeEnum.php":null,"app/Models/Central/Features/Feature.php":null},"models":[["App\\Models\\Central\\Features\\Feature",["code"]]]},"FeaturePermissionSeeder":{"path":"database/seeders/Central/FeaturePermissionSeeder.php","sha256":"0584bccb65e0ff81af86e006c938cb459568a8c5c80ae5ec740534e13d05ed23","dependencies":{"app/Models/Central/Permissions/Permission.php":null,"app/Services/Central/Roles/CentralRoleCatalog.php":"ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985"},"models":[["App\\Models\\Central\\Permissions\\Permission",["name","guard_name"]]]},"FreePlanSeeder":{"path":"database/seeders/Central/FreePlanSeeder.php","sha256":"b77e42192ba546bfe94b6f6db76e903bd604880045db59adab37d37d62ac6984","dependencies":{"app/Enums/Central/Features/PeriodEnum.php":null,"app/Enums/Central/Features/QuotaScopeEnum.php":null,"app/Enums/Central/Features/ValueTypeEnum.php":null,"app/Models/Central/Features/Feature.php":null,"app/Models/Central/Plans/Plan.php":null,"app/Models/Central/Plans/PlanFeature.php":null,"app/Services/Central/Plans/FreePlanCatalog.php":"7f200decef9aaf6667d65305353ae2cbc886009dd1f564c149241ffdfc9bbb35"},"models":[["App\\Models\\Central\\Features\\Feature",["code"]],["App\\Models\\Central\\Plans\\Plan",["code","version"]],["App\\Models\\Central\\Plans\\PlanFeature",["plan_id","feature_id"]]]},"GeographyPermissionSeeder":{"path":"database/seeders/Central/GeographyPermissionSeeder.php","sha256":"1faf0feec956edc25173e27e07ef0677330e4a3a47297dd307d04764247e56df","dependencies":{"app/Models/Central/Permissions/Permission.php":null,"app/Services/Central/Roles/CentralRoleCatalog.php":"ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985"},"models":[["App\\Models\\Central\\Permissions\\Permission",["name","guard_name"]]]},"InvoicePermissionSeeder":{"path":"database/seeders/Central/InvoicePermissionSeeder.php","sha256":"456a20631bd4ed4c8e31cdfa228129d53db436276181540e6dad25475d47aa97","dependencies":{"app/Models/Central/Permissions/Permission.php":null,"app/Services/Central/Roles/CentralRoleCatalog.php":"ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985"},"models":[["App\\Models\\Central\\Permissions\\Permission",["name","guard_name"]]]},"MediaPermissionSeeder":{"path":"database/seeders/Central/MediaPermissionSeeder.php","sha256":"a1c232288a4086ffee731490ec42dab9b47b6939a290e7b75cfc664e71bdf8cb","dependencies":{"app/Models/Central/Permissions/Permission.php":null,"app/Services/Central/Roles/CentralRoleCatalog.php":"ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985"},"models":[["App\\Models\\Central\\Permissions\\Permission",["name","guard_name"]]]},"OperationsPermissionSeeder":{"path":"database/seeders/Central/OperationsPermissionSeeder.php","sha256":"c3e1aeb15f72e1bd6b1cc982a63994ef167aaa363987200a438b81ba4c25a7ce","dependencies":{"app/Models/Central/Permissions/Permission.php":null,"app/Services/Central/Roles/CentralRoleCatalog.php":"ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985"},"models":[["App\\Models\\Central\\Permissions\\Permission",["name","guard_name"]]]},"PaymentPermissionSeeder":{"path":"database/seeders/Central/PaymentPermissionSeeder.php","sha256":"80929d0c4be9cabdce808a197b7f7fddf207a47ba113197c36f68c28963c9f57","dependencies":{"app/Models/Central/Permissions/Permission.php":null,"app/Services/Central/Roles/CentralRoleCatalog.php":"ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985"},"models":[["App\\Models\\Central\\Permissions\\Permission",["name","guard_name"]]]},"PickupPointPermissionSeeder":{"path":"database/seeders/Central/PickupPointPermissionSeeder.php","sha256":"0a71d3fc1f0adae093cc7ed14327c685d0e47ba0686b4230a9de2d0448fb85ce","dependencies":{"app/Models/Central/Permissions/Permission.php":null,"app/Services/Central/Roles/CentralRoleCatalog.php":"ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985"},"models":[["App\\Models\\Central\\Permissions\\Permission",["name","guard_name"]]]},"PlanPermissionSeeder":{"path":"database/seeders/Central/PlanPermissionSeeder.php","sha256":"bee4f20dc4f3afa9e90c4b686567b50b9d00b97b585f8bb6fb0128e83bab4c27","dependencies":{"app/Models/Central/Permissions/Permission.php":null,"app/Services/Central/Roles/CentralRoleCatalog.php":"ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985"},"models":[["App\\Models\\Central\\Permissions\\Permission",["name","guard_name"]]]},"ProductQuotaFeatureSeeder":{"path":"database/seeders/Central/ProductQuotaFeatureSeeder.php","sha256":"9f5a502259704a4109ed0b41c0c1438d27cb8663ebe06577a7d83e661403eccc","dependencies":{"app/Enums/Central/Features/PeriodEnum.php":null,"app/Enums/Central/Features/QuotaScopeEnum.php":null,"app/Enums/Central/Features/ValueTypeEnum.php":null,"app/Models/Central/Features/Feature.php":null},"models":[["App\\Models\\Central\\Features\\Feature",["code"]]]},"QuotaPermissionSeeder":{"path":"database/seeders/Central/QuotaPermissionSeeder.php","sha256":"ffc1c05dcd5deb76d429298ad9b03f529157f141b89e50e49436057c9a312b83","dependencies":{"app/Models/Central/Permissions/Permission.php":null,"app/Services/Central/Roles/CentralRoleCatalog.php":"ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985"},"models":[["App\\Models\\Central\\Permissions\\Permission",["name","guard_name"]]]},"SamexShippingRateSeeder":{"path":"database/seeders/Central/SamexShippingRateSeeder.php","sha256":"49939fa48de3b1b4301810f29a4cbaf5abc0f0ccc6331b8e68a47709d406b785","dependencies":{"app/Enums/Central/Geography/GeoZoneTypeEnum.php":null,"app/Models/Central/Countries/Country.php":null,"app/Models/Central/Geography/GeographicArea.php":null,"app/Models/Central/Shipping/ShippingCarrier.php":null,"app/Models/Central/Shipping/ShippingRate.php":null,"database/data/shipping/samex-wilayas.json":"99364d8365e56cfd284e4d1398fa927e687ec3a50ecc882cf8bd7e0fdb153333","database/seeders/Central/ShippingCarrierSeeder.php":"c52429fb49d4d775ef68ec473ee79d5e833e63c6bae9b3f4468e919198ccbb9d"},"models":[["App\\Models\\Central\\Shipping\\ShippingRate",["carrier_id","geographic_area_id","service","delivery_mode"]]]},"SubscriptionPermissionSeeder":{"path":"database/seeders/Central/SubscriptionPermissionSeeder.php","sha256":"938d634636f8feabd78b6934dd97ef52d340d3e7e8167d565131c50e880a48f6","dependencies":{"app/Models/Central/Permissions/Permission.php":null,"app/Services/Central/Roles/CentralRoleCatalog.php":"ae6dbf8c441c3ea10f9904f22a1d4e6d3530208b0c3508b91d16e7630d60f985"},"models":[["App\\Models\\Central\\Permissions\\Permission",["name","guard_name"]]]},"TenantTeamQuotaFeatureSeeder":{"path":"database/seeders/Central/TenantTeamQuotaFeatureSeeder.php","sha256":"20dbc35dab4a3b96a5b0f082fe74b895f69f14d5dd46787cb8575dbf0fd6f639","dependencies":{"app/Enums/Central/Features/PeriodEnum.php":null,"app/Enums/Central/Features/QuotaScopeEnum.php":null,"app/Enums/Central/Features/ValueTypeEnum.php":null,"app/Models/Central/Features/Feature.php":null},"models":[["App\\Models\\Central\\Features\\Feature",["code"]]]}}
A7SPEC, true, 512, JSON_THROW_ON_ERROR);
    $selected = $plan['seed_additive'] ?? [];
    need(is_array($selected) && array_is_list($selected), 'A7 invalid selection');
    if (!$selected) { return []; }
    need(!$plan['seed_country'] && !$snap['databases']['aydra']['pending'], 'A7 separate seeding from migrations');
    $names = [];
    foreach ($selected as $entry) {
        $name = $entry['name'];
        need(isset($specs[$name]) && !isset($names[$name]), 'A7 unknown or duplicate seeder');
        $names[$name] = true;
        $spec = $specs[$name];
        need($entry['sha256'] === $spec['sha256'] && ($snap['sources'][$spec['path']] ?? null) === $spec['sha256'] && hash_file('sha256','/app/'.$spec['path']) === $spec['sha256'], 'A7 seeder hash mismatch: '.$name);
        $deps = $entry['dependencies'];
        need(sorted(array_keys($deps)) === sorted(array_keys($spec['dependencies'])), 'A7 dependency set mismatch: '.$name);
        foreach ($spec['dependencies'] as $path => $approved) {
            need(is_string($deps[$path]) && preg_match('/^[0-9a-f]{64}$/D',$deps[$path]) && ($approved === null || $deps[$path] === $approved) && is_file('/app/'.$path) && hash_file('sha256','/app/'.$path) === $deps[$path], 'A7 dependency mismatch: '.$name);
        }
    }
    // Fingerprint raw rows, not Eloquent-filtered rows. No contents leave the container.
    // Refuse nontransactional tables and overly large local databases rather than silently sampling.
    $schemas = array_keys($snap['databases']);
    $tables = function () use ($db,$schemas): array {
        $out = [];
        foreach ($schemas as $schema) {
            foreach ($db->select("SELECT TABLE_NAME AS n, ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME",[$schema]) as $t) {
                need($t->e === 'InnoDB' && preg_match('/^[A-Za-z0-9_]+$/D',$t->n), 'A7 unsupported table');
                $out[] = $schema.'.'.$t->n;
            }
        }
        sort($out,SORT_STRING); return $out;
    };
    $tableList = $tables();
    $state = function () use ($db,$tableList,$tables): array {
        need($tables() === $tableList,'A7 table inventory changed');
        $out = []; $total = 0;
        foreach ($tableList as $table) {
            $hashes = [];
            foreach ($db->table($table)->cursor() as $row) {
                need(++$total <= 200000,'A7 row limit exceeded');
                $row = (array)$row; ksort($row,SORT_STRING);
                $hash = hash('sha256',serialize($row));
                $hashes[$hash] = ($hashes[$hash] ?? 0)+1;
            }
            ksort($hashes,SORT_STRING); $out[$table] = $hashes;
        }
        return $out;
    };
    $keys = function (string $table,array $columns) use ($db): void {
        $seen=[];
        foreach ($db->table($table)->select($columns)->cursor() as $row) {
            $key=serialize((array)$row); need(!isset($seen[$key]),'A7 duplicate business key: '.$table); $seen[$key]=true;
        }
    };
    $finalState = null;
    $results = $db->transaction(function () use ($db,$conn,$selected,$specs,$state,$keys,$repeat,&$finalState): array {
        $previous = $state(); $results=[];
        foreach ($selected as $entry) {
            $name=$entry['name']; $GLOBALS['a7_current_seeder']=$name; $targets=[];
            foreach ($specs[$name]['models'] as [$model,$columns]) {
                $instance=new $model;
                need($instance->getConnection() === $db,'A7 model connection mismatch: '.$name);
                $table='aydra.'.$instance->getTable();
                need(isset($previous[$table]),'A7 missing target table: '.$name);
                $targets[$table]=$columns; $keys($table,$columns);
            }
            $before=$previous;
            $run=function () use ($conn,$db,$name): void {
                need(Illuminate\Support\Facades\Artisan::call('db:seed',['--class'=>'Database\\Seeders\\Central\\'.$name,'--database'=>$conn,'--force'=>true,'--no-interaction'=>true])===0,'A7 seeder failed: '.$name);
                need($db->transactionLevel()===1 && !tenancy()->initialized,'A7 transaction or tenancy changed: '.$name);
            };
            $run(); $after=$state(); $changes=[];
            foreach ($before as $table=>$old) {
                $new=$after[$table];
                if (!isset($targets[$table])) { need($new===$old,'A7 unexpected table modification: '.$name.' / '.$table); continue; }
                foreach ($old as $hash=>$count) { need(($new[$hash]??0)>=$count,'A7 existing row changed: '.$name.' / '.$table); }
                $keys($table,$targets[$table]);
                $changes[$table]=['before'=>array_sum($old),'after'=>array_sum($new),'added'=>array_sum($new)-array_sum($old)];
            }
            // A6 already rehearses the exact immutable image before live execution.
            if ($repeat) { $run(); need($state()===$after,'A7 second execution changed rows: '.$name); }
            $previous=$after;
            $results[]=['name'=>$name,'sha256'=>$entry['sha256'],'signature'=>$entry['signature'],'tables'=>$changes,'existing_rows_preserved'=>true,'repeated'=>$repeat];
        }
        $finalState = $previous;
        return $results;
    });
    need($state()===$finalState,'A7 post-commit row change');
    return $results;
}

try {
    $json = file_get_contents($argv[1]);
    if (str_starts_with($json, "\xEF\xBB\xBF")) { $json = substr($json,3); }
    $plan = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    need($plan['version'] === 1 && $plan['kind'] === 'a6_maintenance_plan' && preg_match('/^[0-9a-f]{32}$/D',$plan['run_id']), 'plan identity');
    $snap = $plan['snapshot'];
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $conn = config('tenancy.database.central_connection');
    $db = Illuminate\Support\Facades\DB::connection($conn);
    $server = $db->selectOne('SELECT DATABASE() AS db, @@server_uuid AS uuid');
    need(!tenancy()->initialized && config('tenancy.isolation_mode') === 'dev' && config('mail.default') === 'array', 'DEV context');
    need($db->getConfig('driver') === 'mysql' && $db->getConfig('host') === 'mysql' && $db->getConfig('username') === 'aydra_dev_provisioning' && $server->db === 'aydra' && strtolower($server->uuid) === $snap['server_uuid'], 'server identity');
    // Confirm exact file bytes in the execution image, including all applied migrations.
    $hashCheck = function () use ($snap): void {
        foreach (['central','tenant'] as $scope) {
            $prefix = 'database/migrations/'.$scope.'/'; $actual = [];
            foreach (glob('/app/'.$prefix.'*.php') as $path) { $actual[$prefix.basename($path)] = hash_file('sha256',$path); }
            $expected = array_filter($snap['sources'],fn($p)=>str_starts_with($p,$prefix) && str_ends_with($p,'.php') && !str_contains(substr($p,strlen($prefix)),'/'),ARRAY_FILTER_USE_KEY);
            ksort($actual); ksort($expected); need($actual === $expected, 'migration image hash mismatch');
        }
    };
    $hashCheck();
    $inventory = function () use ($db,$snap): array {
        $tenants = App\Models\Central\Tenants\Tenant::withTrashed()->get();
        $names = ['aydra']; $state = [];
        foreach ($tenants as $tenant) {
            $name = $tenant->database()->getName(); $names[] = $name;
            need(isset($snap['databases'][$name]),'unexpected tenant');
            $entry = $snap['databases'][$name];
            need($tenant->uuid === $entry['tenant_uuid'] && $tenant->schema_version === $entry['schema_version'], 'tenant identity or version changed');
            need($db->table($name.'.shop')->where('singleton',1)->value('tenant_uuid') === $tenant->uuid,'shop identity');
            $state[$name] = rows($db,$name);
        }
        need(sorted($names) === sorted(array_keys($snap['databases'])),'tenant inventory changed');
        $visible = array_map(fn($r)=>$r->schema_name,$db->select("SELECT SCHEMA_NAME AS schema_name FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='aydra' OR LEFT(SCHEMA_NAME,9)='boutique_'"));
        need(sorted($visible) === sorted($names),'visible schema inventory mismatch');
        need($db->table('tenant_schema_deployments')->whereIn('status',[1,2])->count() === 0,'open tenant deployment');
        $state['aydra'] = rows($db,'aydra'); ksort($state); return $state;
    };
    $before = $inventory();
    foreach ($before as $name=>$records) {
        need(sorted(array_column($records,'migration')) === sorted(array_keys($snap['databases'][$name]['applied'])),'migration rows changed since plan');
    }
    // Deliberately conservative guard: known critical business tables must retain their counts.
    // This is not a full row-by-row business integrity proof.
    $businessTables = ['aydra.users','aydra.tenants'];
    foreach (array_keys($before) as $name) {
        if ($name === 'aydra') { continue; }
        foreach (['users','products','orders','categories','media'] as $table) { $businessTables[] = $name.'.'.$table; }
    }
    $counts = function () use ($db,$businessTables): array {
        $out = [];
        foreach ($businessTables as $table) { $out[$table] = $db->table($table)->count(); }
        return $out;
    };
    $businessBefore = $counts();
    $pending = $snap['databases']['aydra']['pending'];
    $expected = array_keys($snap['databases']['aydra']['applied']);
    $paths = [];
    foreach ($pending as $name) {
        need((bool)preg_match('/^[A-Za-z0-9_]{1,255}$/D',$name) && (!$expected || strcmp($name,max($expected)) > 0),'central migration gap');
        $paths[] = '/app/database/migrations/central/'.$name.'.php';
    }
    $country = $plan['seed_country'];
    need(is_bool($country),'invalid seed selection');
    $seedPath = '/app/database/seeders/Central/CountrySeeder.php';
    $seedHash = '70e75c625a527d60ef15f6e9c18900016bb326c1e39a89e2b86219b780c67ee2';
    if ($country) { need(hash_file('sha256',$seedPath)===$seedHash && ($snap['sources']['database/seeders/Central/CountrySeeder.php']??null)===$seedHash,'CountrySeeder source changed'); }
    $run = function () use ($paths,$conn): void {
        if ($paths) { need(Illuminate\Support\Facades\Artisan::call('migrate',['--database'=>$conn,'--path'=>$paths,'--realpath'=>true,'--force'=>true,'--no-interaction'=>true])===0,'central migration failed'); }
    };
    need(empty($plan['seed_additive']) || (!$pending && !$country),'A7 separate seed batch required');
    $run();
    $after = $inventory();
    need(sorted(array_column($after['aydra'],'migration')) === sorted(array_merge($expected,$pending)),'central migration postcondition');
    foreach ($before as $name=>$records) {
        need($name==='aydra' ? array_slice($after[$name],0,count($records))===$records : $after[$name]===$records,'previous migration rows changed');
    }
    if ($argv[2]==='clone') { $run(); need($inventory()===$after,'second central execution not a no-op'); }
    $seedResult = null;
    if ($country) {
        need((new App\Models\Central\Countries\Country)->getConnection() === $db,'country connection mismatch');
        $countryRows = fn()=>App\Models\Central\Countries\Country::withTrashed()->orderBy('id')->get()->mapWithKeys(fn($r)=>[(string)$r->getKey()=>$r->getAttributes()])->all();
        $seed = function () use ($db,$conn,$countryRows): array {
            return $db->transaction(function () use ($conn,$countryRows) {
                $old = $countryRows();
                need(Illuminate\Support\Facades\Artisan::call('db:seed',['--class'=>Database\Seeders\Central\CountrySeeder::class,'--database'=>$conn,'--force'=>true,'--no-interaction'=>true])===0,'CountrySeeder failed');
                $new = $countryRows();
                foreach ($old as $id=>$row) { need(isset($new[$id]) && $new[$id]===$row,'existing country changed'); }
                $codes=['DZ','FR','SA','SD','EG'];
                foreach ($codes as $code) { need(App\Models\Central\Countries\Country::withTrashed()->where('code',$code)->count()===1,'country uniqueness'); }
                foreach (array_diff_key($new,$old) as $row) { need(in_array($row['code'],$codes,true),'unexpected new country'); }
                return ['before'=>count($old),'after'=>count($new),'added'=>count($new)-count($old)];
            });
        };
        $seedResult = $seed(); $seedResult['sha256']=$seedHash;
        if ($argv[2]==='clone') { $again=$seed(); need($again['added']===0,'second seed created rows'); }
        need(hash_file('sha256',$seedPath)===$seedHash,'seeder hash changed');
    }
    $additiveResult = a7SeedBatch($db,$conn,$plan,$snap,$argv[2]==='clone');
    need($inventory()===$after && !tenancy()->initialized,'post-seed inventory mismatch');
    need($counts()===$businessBefore,'selected business table counts changed'); $hashCheck();
    echo json_encode(['version'=>1,'kind'=>'a6_maintenance_result','run_id'=>$plan['run_id'],'target'=>$argv[2],'server_uuid'=>strtolower($server->uuid),'central_applied'=>$pending,'seed_country'=>$seedResult,'seed_additive'=>$additiveResult,'business_counts'=>$businessBefore,'status'=>'verified'], JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $e) {
    if (($argv[2]??null)==='clone' && !empty($plan['seed_additive'])) {
        echo json_encode(['version'=>1,'kind'=>'a7_qualification_refused','run_id'=>$plan['run_id'],'target'=>'clone','seeder'=>$GLOBALS['a7_current_seeder']??'preflight','reason'=>$e instanceof AydraMaintenanceRefusal ? $e->getMessage() : get_class($e)],JSON_THROW_ON_ERROR)."\n"; exit(0);
    }
    fwrite(STDERR,'A6 maintenance refused: '.get_class($e).($e instanceof AydraMaintenanceRefusal ? ' / '.$e->getMessage() : '')."\n"); exit(1);
}
