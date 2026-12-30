<?php

namespace App\Http\Controllers\Central\Admin\Deployments;

use App\Enums\Central\Deployments\ErrorCodeEnum;
use App\Enums\Central\Deployments\OperationEnum;
use App\Enums\Central\Deployments\StatusEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Central\Deployments\DeploymentActionRequest;
use App\Models\Central\Deployments\TenantSchemaDeployment;
use App\Models\Central\Users\User;
use App\Services\Central\Authorization\CentralUserAccess;
use App\Services\Central\Tenants\TenantDeploymentService;
use App\Services\Central\Tenants\TenantSchemaVersions;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class TenantDeploymentController extends Controller
{
    public function __construct(private TenantDeploymentService $deployments, private TenantSchemaVersions $versions) {}

    public function index(Request $request): View
    {
        return view('central.pages.admin.deployments.index', $this->indexData($request));
    }

    /** @return array<string, mixed> */
    private function indexData(Request $request): array
    {
        $actor = $this->centralActor();
        Gate::forUser($actor)->authorize('viewAny', TenantSchemaDeployment::class);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::enum(StatusEnum::class)],
            'operation' => ['nullable', Rule::enum(OperationEnum::class)],
            'sort' => ['nullable', Rule::in(['operation', 'status', 'attempt_number', 'target_version', 'created_at'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);

        $canMigrate = app(CentralUserAccess::class)->allows($actor, 'saas.deployments.migrate');
        $available = $canMigrate ? $this->deployments->availableMigrations($actor) : null;

        return [
            'deployments' => $this->deployments->search($actor, $filters),
            'migrationSchedule' => Schema::hasTable('tenant_migration_schedules') && Schema::hasColumn('tenant_migration_schedules', 'start_date')
                ? DB::table('tenant_migration_schedules')->where('id', 1)->first() : null,
            'migrationAutoApplyAvailable' => Schema::hasTable('tenant_migration_schedules')
                && Schema::hasColumn('tenant_migration_schedules', 'auto_apply'),
            'canScheduleMigration' => $canMigrate,
            'availableMigrations' => $available,
            'latestMigrationVersion' => $available === null ? null : $this->versions->latest(),
            'migrationListState' => $available === null ? null : $this->deployments->migrationListState($available),
        ];
    }

    public function liveIndex(Request $request): JsonResponse
    {
        $data = $this->indexData($request);
        $data['deployments']->withPath(route('central.deployments.index'));

        $listState = $data['deployments']->getCollection()->map(fn ($deployment) => [
            $deployment->getAttributes(), $deployment->tenant?->getAttributes(),
        ])->all();

        return response()->json([
            'versions' => [
                'list' => $this->liveVersion([$listState, $data['deployments']->total(), $data['deployments']->currentPage()]),
                'available' => $this->liveVersion([$data['canScheduleMigration'], $data['migrationListState'], csrf_token()]),
            ],
            'list' => view('central.pages.admin.deployments.live-list', $data)->render(),
            'available' => view('central.pages.admin.deployments.live-available', $data)->render(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function migrateAvailable(Request $request): RedirectResponse
    {
        $actor = $this->centralActor();
        $target = $this->versions->latest();
        $available = $this->deployments->availableMigrations($actor);
        $data = $request->validate(['expected_state' => ['required', 'string', 'size:64']]);
        if (! hash_equals($this->deployments->migrationListState($available), $data['expected_state'])) {
            throw ValidationException::withMessages(['migration' => 'La liste des boutiques a changé. Consultez-la avant de confirmer.']);
        }

        $started = 0;
        $failed = 0;
        foreach ($available as $deployment) {
            try {
                $tenant = $deployment->tenant;
                if ($tenant === null) {
                    $failed++;

                    continue;
                }
                $this->deployments->migrate($actor, $tenant, $target, $deployment->managementState());
                $started++;
            } catch (Throwable $exception) {
                $failed++;
                Log::warning('Migration groupée non lancée.', ['deployment_uuid' => $deployment->uuid, 'exception_class' => $exception::class]);
            }
        }

        $message = $failed === 0
            ? $started.' migration(s) mise(s) en file.'
            : $started.' migration(s) mise(s) en file ; '.$failed.' n’ont pas pu être lancées. Consultez les déploiements.';

        return redirect()->route('central.deployments.index')->with('status', $message);
    }

    public function schedule(Request $request): RedirectResponse
    {
        $actor = $this->centralActor();
        abort_unless(app(CentralUserAccess::class)->allows($actor, 'saas.deployments.migrate'), 403);
        abort_unless(Schema::hasTable('tenant_migration_schedules') && Schema::hasColumn('tenant_migration_schedules', 'start_date'), 503);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'auto_apply' => ['sometimes', 'boolean'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'run_time' => ['required_if:enabled,1', 'nullable', 'date_format:H:i'],
            'timezone' => ['required_if:enabled,1', 'nullable', 'timezone'],
            'version' => ['required', 'integer', 'min:1'],
        ]);
        $autoApplyAvailable = Schema::hasColumn('tenant_migration_schedules', 'auto_apply');
        DB::transaction(function () use ($actor, $data, $autoApplyAvailable): void {
            $schedule = DB::table('tenant_migration_schedules')->where('id', 1)->lockForUpdate()->first();
            $currentActor = User::whereKey($actor->id)->first();
            abort_unless($schedule !== null && $currentActor instanceof User
                && app(CentralUserAccess::class)->allows($currentActor, 'saas.deployments.migrate'), 403);
            if ((int) $schedule->version !== (int) $data['version']) {
                throw ValidationException::withMessages(['version' => 'La programmation a changé. Rechargez la page.']);
            }
            $updates = [
                'enabled' => (bool) $data['enabled'], 'start_date' => $data['start_date'] ?? null, 'run_time' => $data['run_time'] ?? null,
                'timezone' => $data['timezone'] ?? null, 'updated_by_id' => $actor->id,
                'version' => $schedule->version + 1, 'last_run_on' => null, 'updated_at' => now(),
            ];
            if ($autoApplyAvailable && array_key_exists('auto_apply', $data)) {
                $updates['auto_apply'] = (bool) $data['auto_apply'];
            }
            DB::table('tenant_migration_schedules')->where('id', 1)->update($updates);
            activity()->causedBy($actor)->event('tenant_migration_schedule_updated')
                ->withProperties([
                    'enabled' => (bool) $data['enabled'],
                    'auto_apply' => $autoApplyAvailable ? (bool) ($data['auto_apply'] ?? $schedule->auto_apply ?? false) : false,
                    'date' => $data['start_date'] ?? null,
                    'time' => $data['run_time'] ?? null,
                    'timezone' => $data['timezone'] ?? null,
                ])
                ->log('Programmation des migrations modifiée.');
        }, 3);

        return redirect()->route('central.deployments.index')->with('status', 'Programmation des migrations enregistrée.');
    }

    public function show(TenantSchemaDeployment $deployment): View
    {
        return view('central.pages.admin.deployments.show', $this->showData($deployment));
    }

    /** @return array<string, mixed> */
    private function showData(TenantSchemaDeployment $deployment): array
    {
        $actor = $this->centralActor();
        Gate::forUser($actor)->authorize('view', $deployment);

        return [
            'deployment' => $deployment->load('tenant'),
            'latestVersion' => $this->versions->latest(),
            'isLatest' => $this->isLatest($deployment),
            'attempts' => $this->attempts($deployment),
            'error' => $this->errorFor($actor, $deployment),
        ];
    }

    public function liveShow(TenantSchemaDeployment $deployment): JsonResponse
    {
        $data = $this->showData($deployment);

        $tenant = $deployment->tenant;
        $actions = [
            Gate::allows('provision', $deployment),
            Gate::allows('retry', $deployment),
            $tenant !== null && Gate::allows('migrate', [TenantSchemaDeployment::class, $tenant]),
        ];

        return response()->json([
            'versions' => ['detail' => $this->liveVersion([
                $deployment->getAttributes(), $tenant?->getAttributes(),
                $data['attempts']->map(fn ($attempt) => $attempt->getAttributes())->all(),
                $data['latestVersion'], $data['isLatest'], $data['error'], $actions, csrf_token(),
            ])],
            'detail' => view('central.pages.admin.deployments.live-detail', $data)->render(),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function liveVersion(array $state): string
    {
        return hash('sha256', serialize($state));
    }

    public function provision(DeploymentActionRequest $request, TenantSchemaDeployment $deployment): RedirectResponse
    {
        $this->deployments->provision($this->centralActor(), $deployment, $request->validated('expected_state'));

        return $this->result($deployment, 'Provisionnement remis en file. Le worker central traitera la demande.');
    }

    public function migrate(DeploymentActionRequest $request, TenantSchemaDeployment $deployment): RedirectResponse
    {
        $created = $this->deployments->migrate(
            $this->centralActor(),
            $deployment->tenant,
            $request->validated('target_version'),
            $request->validated('expected_state'),
        );

        return $this->result($created, 'Migration demandée. La boutique reste indisponible pendant le traitement.');
    }

    public function retry(DeploymentActionRequest $request, TenantSchemaDeployment $deployment): RedirectResponse
    {
        $created = $this->deployments->retry($this->centralActor(), $deployment, $request->validated('expected_state'));

        return $this->result($created, 'Demande de reprise prise en compte. Consultez l’état de la tentative ; l’échec précédent est conservé.');
    }

    /** Vrai si aucune opération plus récente n'existe pour la boutique. */
    private function isLatest(TenantSchemaDeployment $deployment): bool
    {
        return ! TenantSchemaDeployment::where('tenant_id', $deployment->tenant_id)
            ->where('id', '>', $deployment->id)
            ->exists();
    }

    /**
     * Tentatives de la même opération (même corrélation), de la première à la dernière.
     *
     * @return Collection<int, TenantSchemaDeployment>
     */
    private function attempts(TenantSchemaDeployment $deployment): Collection
    {
        return TenantSchemaDeployment::where('tenant_id', $deployment->tenant_id)
            ->where('correlation_id', $deployment->correlation_id)
            ->orderBy('attempt_number')
            ->get(['uuid', 'attempt_number', 'status', 'created_at']);
    }

    /** L'explication de l'échec n'est montrée qu'à qui a la permission d'en voir les détails. */
    private function errorFor(User $actor, TenantSchemaDeployment $deployment): ?string
    {
        if ($deployment->status !== StatusEnum::FAILED || ! Gate::forUser($actor)->allows('viewErrors', $deployment)) {
            return null;
        }

        return ErrorCodeEnum::explain($deployment->error_code);
    }

    /** Fiche du déploiement si l'acteur peut la voir, sinon tableau de bord. */
    private function result(TenantSchemaDeployment $deployment, string $message): RedirectResponse
    {
        $canView = Gate::forUser($this->centralActor())->allows('view', $deployment);

        return redirect()
            ->route($canView ? 'central.deployments.show' : 'dashboard', $canView ? $deployment : [])
            ->with('status', $message);
    }
}
