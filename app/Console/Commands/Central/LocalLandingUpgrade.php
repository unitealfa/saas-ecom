<?php

namespace App\Console\Commands\Central;

use App\Enums\Central\Deployments\StatusEnum as DeploymentStatus;
use App\Enums\Central\Tenants\StatusEnum as TenantStatus;
use App\Models\Central\Deployments\TenantSchemaDeployment;
use App\Models\Central\Tenants\Tenant;
use App\Models\Central\Users\User;
use App\Models\Tenant\Shop\Shop;
use App\Services\Central\Authorization\CentralUserAccess;
use App\Services\Central\Plans\LocalDemoLandingPlan;
use App\Services\Central\Tenants\LocalDemoRuntime;
use App\Services\Central\Tenants\TenantDeploymentService;
use App\Services\Central\Tenants\TenantSchemaVersions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Throwable;

/** Only the reviewed Landing migration files, via normal Laravel deployment records/jobs. */
final class LocalLandingUpgrade extends Command
{
    protected $signature = 'aydra:local-landing-upgrade {--apply} {--links} {--server=} {--digest=}';

    protected $description = 'Précontrôle puis déploiement local qualifié des migrations Landing Pages.';

    private const array REVIEWED = [
        '2026_12_21_090000_add_landing_page_urls_and_product_uniqueness' => 'b10df472a581a1d10fcbc9d7609ed9c2c8c590f05dfd138c61ccc83daaf09b55',
        '2026_12_21_090100_create_content_page_revisions' => '81c7a81ccf16a881a15adb5c76b6990574cba7a03fd87ca369f3628b5ea5df2a',
        '2026_12_21_140000_allow_multiple_landing_pages_per_product' => 'fe9c33c9539985fdb319e27029858105b9911bfba13015ba020121576f7ca7f8',
    ];

    private bool $manualDeploymentRequired = false;

    public function handle(TenantSchemaVersions $versions, TenantDeploymentService $deployments, CentralUserAccess $access): int
    {
        try {
            if (! LocalDemoRuntime::verified(provisioning: true)) {
                throw new LogicException('Profil Docker local vérifié requis.');
            }
            if (config('tenancy.isolation_mode') === 'stable'
                && preg_match('/\A[a-f0-9]{40}\z/D', (string) getenv('AYDRA_STABLE_LOCAL_RELEASE_SHA')) !== 1) {
                throw new LogicException('Version STABLE immuable non attestée.');
            }
            if ($this->option('links')) {
                if ($this->option('apply')) {
                    throw new LogicException('Sélectionner une seule opération.');
                }
                $this->line(json_encode($this->links(), JSON_THROW_ON_ERROR));
                return self::SUCCESS;
            }
            $connection = DB::connection(config('tenancy.database.central_connection'));
            $server = (string) $connection->selectOne('SELECT @@server_uuid AS uuid')->uuid;
            $plan = $this->plan($versions);
            $digest = hash('sha256', json_encode([$server, $plan], JSON_THROW_ON_ERROR));
            if (! $this->option('apply')) {
                $this->line(json_encode(['version' => 1, 'server' => $server, 'digest' => $digest,
                    'pending' => count($plan), 'manual_required' => $this->manualDeploymentRequired], JSON_THROW_ON_ERROR));
                return self::SUCCESS;
            }
            if ($this->manualDeploymentRequired) {
                throw new LogicException('Migration tenant hors périmètre Landing Pages. Déploiement manuel requis.');
            }
            if (getenv('AYDRA_LOCAL_LANDING_BACKUP_VERIFIED') !== '1'
                || ! hash_equals($server, (string) $this->option('server'))
                || ! hash_equals($digest, (string) $this->option('digest'))) {
                throw new LogicException('Précontrôle ou sauvegarde non attestés. Aucun déploiement lancé.');
            }
            $actor = User::whereHas('roles', fn ($query) => $query->where('name', 'root')->where('guard_name', 'central')->where('is_super_admin', true))
                ->get()->first(fn (User $user): bool => $access->allows($user, 'saas.deployments.migrate'));
            if (! $actor instanceof User) {
                throw new LogicException('Administrateur de déploiement autorisé indisponible.');
            }
            // Serialize against another automatic runner; business service also locks each tenant.
            if ((int) $connection->selectOne("SELECT GET_LOCK('aydra:local:landing-upgrade:v1', 0) AS acquired")->acquired !== 1) {
                throw new LogicException('Déploiement Landing Pages déjà en cours.');
            }
            try {
                if ($plan !== $this->plan($versions) || $this->manualDeploymentRequired) {
                    throw new LogicException('État des boutiques modifié depuis le précontrôle.');
                }
                foreach ($plan as $item) {
                    $tenant = Tenant::where('uuid', $item['uuid'])->firstOrFail();
                    $job = $deployments->migrate($actor, $tenant, $versions->latest(), $item['deployment'], singleAttempt: true);
                    $this->awaitDeployment($job);
                    $this->info('[PASS] LANDING_TENANT_MIGRATED '.$tenant->slug);
                }
                if ($this->plan($versions) !== []) {
                    throw new LogicException('Des migrations restent en attente.');
                }
                $this->info('[PASS] LOCAL_LANDING_UPGRADE_COMPLETE');
            } finally {
                $connection->selectOne("SELECT RELEASE_LOCK('aydra:local:landing-upgrade:v1') AS released");
            }
            return self::SUCCESS;
        } catch (Throwable $exception) {
            // SQL errors may contain sensitive values; only expose explicitly sanitized checks.
            $this->error($exception instanceof LogicException ? $exception->getMessage()
                : 'Déploiement local refusé ou interrompu. Consultez le journal des déploiements; aucune reprise automatique.');
            return self::FAILURE;
        }
    }

    /** @return list<array{uuid:string, pending:list<string>, deployment:string, schema:string}> */
    private function plan(TenantSchemaVersions $versions): array
    {
        $this->manualDeploymentRequired = false;
        $names = array_map(fn (string $path): string => pathinfo($path, PATHINFO_FILENAME), $versions->files());
        if (array_diff(array_keys(self::REVIEWED), $names) !== []) {
            throw new LogicException('Migrations Landing Pages manquantes.');
        }
        foreach (self::REVIEWED as $name => $hash) {
            if (hash_file('sha256', database_path('migrations/tenant/'.$name.'.php')) !== $hash) {
                throw new LogicException('Empreinte migration Landing Pages non qualifiée.');
            }
        }
        $result = [];
        foreach (Tenant::whereNotNull('provisioned_at')->orderBy('id')->get() as $tenant) {
            $ledger = $tenant->run(function () use ($tenant, $names): array {
                $db = DB::connection('tenant');
                $schema = Schema::connection('tenant');
                if ($db->getDatabaseName() !== $tenant->database()->getName()
                    || ! $schema->hasTable('migrations') || ! $schema->hasTable('shop')
                    || Shop::where('singleton', 1)->value('tenant_uuid') !== $tenant->uuid) {
                    throw new LogicException('Identité de boutique ou historique non vérifié.');
                }
                $applied = $db->table('migrations')->orderBy('migration')->pluck('migration')->all();
                if (array_values(array_intersect($names, $applied)) !== $applied
                    || array_slice($names, 0, count($applied)) !== $applied) {
                    throw new LogicException('Historique tenant divergent ou migration hors ordre.');
                }
                $pending = array_values(array_diff($names, $applied));
                $landingPending = array_values(array_intersect($pending, array_keys(self::REVIEWED)));
                $manualRequired = array_diff($pending, array_keys(self::REVIEWED)) !== []
                    || ($landingPending !== [] && array_slice($names, -count(self::REVIEWED)) !== array_keys(self::REVIEWED));
                [$first, $second, $third] = array_keys(self::REVIEWED);
                // Detect previous partial MySQL DDL; never attempt to drop or repair it automatically.
                $urlTable = $schema->hasTable('content_page_urls');
                $generated = $schema->hasColumn('content_pages', 'landing_product_id');
                $revisionTable = $schema->hasTable('content_page_revisions');
                if (in_array($first, $pending, true) ? ($urlTable || $generated) : (! $urlTable || ! $generated)) {
                    throw new LogicException('Schéma des adresses partiel; revue nécessaire.');
                }
                if (in_array($second, $pending, true) === $revisionTable) {
                    throw new LogicException('Schéma des révisions partiel; revue nécessaire.');
                }
                $oldIndex = $schema->hasIndex('content_pages', 'uq_content_pages_landing_product', 'unique');
                $newIndex = collect($schema->getIndexes('content_pages'))->firstWhere('name', 'ix_content_pages_product_quota');
                if ($oldIndex !== (! in_array($first, $pending, true) && in_array($third, $pending, true))
                    || ($newIndex !== null) !== (! in_array($third, $pending, true))
                    || ($newIndex !== null && ($newIndex['unique'] || $newIndex['columns'] !== ['page_kind', 'product_id', 'deleted_at', 'id']))) {
                    throw new LogicException('Index des Landing Pages incompatible avec l’historique SQL.');
                }
                if (! in_array($second, $pending, true)) {
                    $triggers = $db->table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA', $db->getDatabaseName())
                        ->whereIn('TRIGGER_NAME', ['guard_content_page_revisions_update', 'guard_content_page_revisions_delete'])->count();
                    if ($triggers !== 2) {
                        throw new LogicException('Historique des révisions incomplet; aucune réparation destructive.');
                    }
                }
                if (in_array($first, $pending, true) && $db->table('content_pages')->where('page_kind', 2)
                    ->select('product_id')->groupBy('product_id')->havingRaw('COUNT(*) > 1')->exists()) {
                    throw new LogicException('Plusieurs Landing Pages pour le même produit; aucune suppression automatique.');
                }
                return ['pending' => $landingPending, 'last' => end($applied), 'manual_required' => $manualRequired];
            });
            if ($tenant->schema_version !== $ledger['last']) {
                throw new LogicException('Version centrale de boutique différente de son historique SQL.');
            }
            $this->manualDeploymentRequired = $this->manualDeploymentRequired || $ledger['manual_required'];
            if ($ledger['pending'] === []) {
                continue;
            }
            if (! in_array($tenant->status, [TenantStatus::ACTIVE, TenantStatus::INACTIVE, TenantStatus::SUSPENDED, TenantStatus::OVER_QUOTA], true)) {
                throw new LogicException('Boutique non disponible pour une migration automatique.');
            }
            $latest = TenantSchemaDeployment::where('tenant_id', $tenant->id)->latest('id')->first();
            if ($latest === null || $latest->status !== DeploymentStatus::SUCCEEDED) {
                throw new LogicException('Déploiement antérieur non terminé ou en échec; revue nécessaire.');
            }
            $result[] = ['uuid' => $tenant->uuid, 'pending' => $ledger['pending'],
                'deployment' => $latest->managementState(), 'schema' => $tenant->schema_version];
        }
        return $result;
    }

    /** @return list<array{host:string, slug:string, status:int}> */
    private function links(): array
    {
        $result = [];
        $specs = [
            'demo-atlas' => ['829911e2-f819-43f3-8254-b53a740bf4ad', ['demo-lampe-de-table', 'demo-t-shirt-atlas', 'demo-pochette-textile', 'demo-sweat-confort']],
            'demo-nova' => ['c65d189e-99c8-4ec3-9c27-43a862d1c3df', ['demo-souris-sans-fil', 'demo-clavier-compact', 'demo-chargeur-usb', 'demo-casque-stereo']],
        ];
        // Resolve the existing reservations, not a fixed UUID: earlier seeders
        // adopted accounts with their own immutable public identifier.
        $tenants = [];
        foreach ($specs as $slug => [$key, $products]) {
            $tenant = Tenant::where('slug', $slug)->where('creation_key', $key)
                ->where('status', TenantStatus::ACTIVE)->whereNotNull('provisioned_at')->first();
            if ($tenant === null) {
                return [];
            }
            $tenants[$slug] = $tenant;
        }
        $owner = $tenants['demo-atlas']->owner;
        if ($owner === null || $tenants['demo-nova']->user_id !== $owner->id
            || ! LocalDemoLandingPlan::recognizesOwner($owner)) {
            return [];
        }
        foreach ($specs as $slug => [$key, $products]) {
            $tenant = $tenants[$slug];
            $host = $slug.'.'.config('tenancy.saas_base_domain');
            $rows = $tenant->run(function () use ($host, $products): array {
                $rows = [];
                $pages = \App\Models\Tenant\Storefront\ContentPage::withTrashed()->where('page_kind', 2)
                    ->whereHas('product', fn ($query) => $query->whereIn('slug', $products))
                    ->with(['product', 'additionalUrls'])->get();
                foreach ($pages as $page) {
                    $status = ! $page->trashed() && $page->is_published && $page->published_at?->lte(now())
                        && app(\App\Services\Tenant\Storefront\PublicCatalog::class)->visibleProducts()->whereKey($page->product_id)->exists() ? 200 : 404;
                    foreach ([$page->slug, ...$page->additionalUrls->pluck('slug')->all()] as $link) {
                        if (is_string($link) && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $link) === 1) {
                            $allowed = app(\App\Services\Tenant\Storefront\LandingPageManager::class)->publicLinkAllowed($page, $link);
                            $rows[] = ['host' => $host, 'slug' => $link, 'status' => $allowed ? $status : 404];
                        }
                    }
                }
                return $rows;
            });
            array_push($result, ...$rows);
        }
        return $result;
    }

    private function awaitDeployment(TenantSchemaDeployment $deployment): void
    {
        for ($i = 0; $i < 150; $i++) {
            $deployment->refresh();
            if ($deployment->status === DeploymentStatus::SUCCEEDED) {
                return;
            }
            if (in_array($deployment->status, [DeploymentStatus::FAILED, DeploymentStatus::CANCELLED], true)) {
                throw new LogicException('Déploiement tenant en échec. Sauvegarde conservée.');
            }
            sleep(2);
        }
        throw new LogicException('Attente du déploiement expirée. Aucune seconde exécution automatique.');
    }
}
