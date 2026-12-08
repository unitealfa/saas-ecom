<?php

namespace App\Services\Central\Tenants;

use App\Enums\Central\Deployments\OperationEnum;
use App\Enums\Central\Deployments\StatusEnum as DeploymentStatus;
use App\Enums\Central\Tenants\StatusEnum;
use App\Enums\Central\Users\StatusEnum as UserStatus;
use App\Enums\VerificationStatusEnum;
use App\Models\Central\Audit\Activity;
use App\Models\Central\Deployments\TenantSchemaDeployment;
use App\Models\Central\Features\Feature;
use App\Models\Central\Plans\PlanFeature;
use App\Models\Central\Subscriptions\Subscription;
use App\Models\Central\Tenants\Tenant;
use App\Models\Central\Users\User;
use App\Services\Central\Authorization\AuthorizationMutation;
use App\Services\Central\Authorization\CentralUserAccess;
use App\Services\Central\Subscriptions\DefaultSubscription;
use App\Services\Central\Subscriptions\QuotaChoices;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;

class TenantStatusService
{
    private const array ACTIONS = ['suspend', 'activate', 'archive', 'archiveOwn'];

    /** Déploiements encore ouverts (en attente ou en cours). */
    private const array OPEN_DEPLOYMENT = [DeploymentStatus::PENDING, DeploymentStatus::RUNNING];

    private const array PROVISIONING_STATUSES = [StatusEnum::PROVISIONING, StatusEnum::PROVISIONING_FAILED];

    private const array ACTIVATABLE_STATUSES = [StatusEnum::INACTIVE, StatusEnum::SUSPENDED, StatusEnum::OVER_QUOTA];

    /** Statuts gérés par le quota de boutiques. */
    private const array QUOTA_STATUSES = [StatusEnum::ACTIVE, StatusEnum::OVER_QUOTA];

    public function __construct(
        private readonly AuthorizationMutation $mutations,
        private readonly DefaultSubscription $subscriptions,
        private readonly TenantProfileProjection $profiles,
        private readonly CentralUserAccess $access,
    ) {}

    public function completeProvisioning(Tenant $tenant, int $deploymentId): void
    {
        $this->mutations->transaction(function () use ($tenant, $deploymentId): void {
            [$owner, $shops, $tenant] = $this->lockOwnerShops($tenant);
            $deployment = TenantSchemaDeployment::whereKey($deploymentId)->lockForUpdate()->firstOrFail();

            if ($tenant === null || $deployment->tenant_id !== $tenant->id || $deployment->status !== DeploymentStatus::RUNNING) {
                throw new LogicException('The provisioning reservation is no longer current.');
            }

            $deployment->update(['status' => DeploymentStatus::SUCCEEDED, 'ended_at' => now()]);

            if (! in_array($tenant->status, self::PROVISIONING_STATUSES, true)) {
                return;
            }

            $this->profiles->assertPrepared($tenant, $owner);

            $createdByAdmin = Activity::forSubject($tenant)
                ->where('event', 'provisioning_requested')
                ->whereNotNull('causer_id')
                ->where('causer_id', '!=', $owner->id)
                ->exists();

            if (! $this->isOwnerEligible($owner, requireVerifiedEmail: ! $createdByAdmin)) {
                $tenant->status = StatusEnum::INACTIVE;
                $tenant->save();

                $this->audit(null, $tenant, 'tenant_provisioned_blocked',
                    ['reason' => 'owner_ineligible', 'deployment_uuid' => $deployment->uuid],
                    'Boutique initialisée, accès bloqué par l’état du propriétaire.');

                return;
            }

            $grant = $this->shopsGrant($this->subscriptions->ensure($owner), required: false);

            $activeCount = $shops->where('id', '!=', $tenant->id)->where('status', StatusEnum::ACTIVE)->count();
            if ($grant === null || ! $grant->is_active || ($grant->limit !== null && $activeCount >= $grant->limit)) {
                $tenant->forceFill(['status' => StatusEnum::OVER_QUOTA, 'over_quota_since_at' => now()])->save();
            } else {
                $tenant->forceFill(['status' => StatusEnum::ACTIVE, 'over_quota_since_at' => null])->save();
            }

            $this->audit(null, $tenant,
                $deployment->operation === OperationEnum::MIGRATION ? 'tenant_schema_migrated' : 'tenant_provisioned',
                [
                    'status' => $tenant->status->value,
                    'deployment_uuid' => $deployment->uuid,
                    'source_version' => $deployment->source_version,
                    'target_version' => $deployment->target_version,
                ],
                'Opération technique terminée et état d’accès calculé automatiquement.');
        });
    }

    /** Appelé pendant la transaction d'attribution, après verrouillage du propriétaire. */
    public function rebalanceForSubscription(User $actor, User $owner): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Subscription quota reconciliation requires a transaction.');
        }
        Gate::forUser($actor)->authorize('assign', Subscription::class);
        $owner = User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
        /** @var Collection<int, Tenant> $shops */
        $shops = Tenant::where('user_id', $owner->id)->orderBy('id')->lockForUpdate()->get();
        if ($shops->isNotEmpty()) {
            $this->assertOwnerEligible($owner);
            $this->rebalance($actor, $owner, $shops, null, 'Attribution d’un abonnement');
        }
    }

    /** Applique une transition arrivée à échéance avant d'autoriser l'accès à une boutique. */
    public function synchronizeSubscription(User $owner): void
    {
        if (! Subscription::where('user_id', $owner->id)->dueForResolution()->exists()) {
            return;
        }

        $this->subscriptions->ensure($owner);
    }

    /** Réconciliation synchrone appelée par DefaultSubscription avant le commit. */
    public function applySubscriptionQuota(User $owner, Subscription $subscription, ?User $actor = null): void
    {
        if (DB::transactionLevel() === 0 || $subscription->user_id !== $owner->id) {
            throw new LogicException('Subscription quota reconciliation requires its owner transaction.');
        }

        $owner = User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
        /** @var Collection<int, Tenant> $shops */
        $shops = Tenant::where('user_id', $owner->id)->orderBy('id')->lockForUpdate()->get();
        if ($shops->isEmpty() || ! $this->isOwnerEligible($owner)) {
            return;
        }

        if (app(QuotaChoices::class)->defer($owner, $subscription, $subscription->plan_id, $subscription)) {
            return;
        }
    }

    public function prepareQuotaShops(User $owner, ?User $actor = null): void
    {
        if (tenancy()->initialized || DB::transactionLevel() === 0) {
            throw new LogicException('Quota preparation requires the central transaction.');
        }

        $owner = User::whereKey($owner->id)->lockForUpdate()->firstOrFail();

        /** @var Collection<int, Tenant> $shops */
        $shops = Tenant::where('user_id', $owner->id)->orderBy('id')->lockForUpdate()->get();

        foreach ($this->eligibleShops($shops) as $shop) {
            if ($shop->status === StatusEnum::ACTIVE) {
                $this->preparedForAutomaticQuota($actor, $owner, $shop);
            }
        }
    }

    private function preparedForAutomaticQuota(?User $actor, User $owner, Tenant $shop): bool
    {
        try {
            $this->profiles->assertPrepared($shop, $owner);

            return true;
        } catch (ValidationException) {
            $before = $shop->status;
            $shop->forceFill(['status' => StatusEnum::INACTIVE, 'over_quota_since_at' => null])->save();
            $this->audit($actor, $shop, 'tenant_subscription_access_blocked', [
                'before' => ['status' => $before->value],
                'after' => ['status' => StatusEnum::INACTIVE->value],
                'reason' => 'Préparation technique de la boutique à vérifier.',
            ], 'Accès bloqué : la préparation technique doit être vérifiée.');

            return false;
        }
    }

    public function change(User $actor, Tenant $tenant, string $action, StatusEnum $expected, ?string $reason): void
    {
        abort_unless(in_array($action, self::ACTIONS, true), 403);

        $this->mutations->transaction(function () use ($actor, $tenant, $action, $expected, $reason): void {
            [$owner, $shops, $tenant] = $this->lockOwnerShops($tenant);
            abort_if($tenant === null, 404);

            if ($action === 'archiveOwn') {
                abort_unless($actor->id === $owner->id, 403);
            }

            Gate::forUser($actor)->authorize($action, $tenant);

            if ($tenant->status !== $expected) {
                $this->fail('tenant', 'L’état a changé. Rechargez la boutique avant de continuer.');
            }

            $deployments = TenantSchemaDeployment::where('tenant_id', $tenant->id)
                ->whereIn('status', self::OPEN_DEPLOYMENT)
                ->orderBy('id')->lockForUpdate()->get();

            if ($deployments->contains('status', DeploymentStatus::RUNNING)) {
                $this->fail('tenant', 'Une opération technique est en cours. Attendez sa fin.');
            }

            $before = $tenant->status;

            $changed = match ($action) {
                'archive', 'archiveOwn' => $this->archive($tenant, $deployments),
                'suspend' => $this->suspend($tenant, $deployments),
                'activate' => $this->activate($actor, $owner, $shops, $tenant, $deployments, $reason),
            };

            if (! $changed) {
                return;
            }

            $this->audit($actor, $tenant, 'tenant_'.$action, [
                'before' => ['status' => $before->value],
                'after' => ['status' => $tenant->status->value],
                'reason' => $reason,
            ], 'État administratif de la boutique modifié.');
        });
    }

    public function restore(User $actor, Tenant $tenant): void
    {
        $this->mutations->transaction(function () use ($actor, $tenant): void {
            User::withTrashed()->whereKey($tenant->user_id)->lockForUpdate()->firstOrFail();
            $current = Tenant::withTrashed()->whereKey($tenant->id)->where('uuid', $tenant->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('restore', $current);
            $status = $this->isProvisioned($current) ? StatusEnum::INACTIVE : StatusEnum::PROVISIONING_FAILED;
            $current->forceFill(['deleted_at' => null, 'status' => $status])->save();
            $this->audit($actor, $current, 'tenant_restored', [
                'before' => ['status' => StatusEnum::DELETED->value],
                'after' => ['status' => $status->value],
            ], 'Boutique restaurée sans activation automatique.');
        });
    }

    /** @param array<string, int|string> $priorities */
    public function priorities(User $actor, Tenant $tenant, array $priorities, ?string $reason): void
    {
        $this->mutations->transaction(function () use ($actor, $tenant, $priorities, $reason): void {
            [$owner, $shops, $tenant] = $this->lockOwnerShops($tenant);
            abort_if($tenant === null, 404);

            Gate::forUser($actor)->authorize('updatePriorities', $tenant);

            $priorities = array_map(intval(...), $priorities);
            $uuids = $shops->pluck('uuid')->all();

            // Chaque boutique exactement une fois, avec les rangs 1..N sans doublon.
            $valid = count($priorities) === count($uuids)
                && array_diff($uuids, array_keys($priorities)) === []
                && collect($priorities)->sort()->values()->all() === range(1, count($uuids));

            if (! $valid) {
                $this->fail('priorities', 'Classez toutes les boutiques de ce propriétaire une seule fois, de 1 au nombre de boutiques.');
            }

            $this->assertOwnerEligible($owner);

            $before = $shops->mapWithKeys(fn (Tenant $shop): array => [$shop->uuid => $shop->activation_priority])->all();

            foreach ($shops as $shop) {
                $shop->activation_priority = $priorities[$shop->uuid];
                $shop->save();
            }

            $this->audit($actor, $tenant, 'tenant_priorities_updated',
                ['before' => $before, 'after' => $priorities, 'reason' => $reason],
                'Priorités des boutiques du propriétaire modifiées.');
        });
    }

    /** @return array{User, Collection<int, Tenant>, Tenant|null} */
    private function lockOwnerShops(Tenant $tenant): array
    {
        $owner = User::withTrashed()->whereKey($tenant->user_id)->lockForUpdate()->firstOrFail();
        /** @var Collection<int, Tenant> $shops */
        $shops = Tenant::where('user_id', $owner->id)->orderBy('id')->lockForUpdate()->get();
        $current = $shops->first(fn (Tenant $shop): bool => $shop->id === $tenant->id && $shop->uuid === $tenant->uuid);

        return [$owner, $shops, $current];
    }

    /** @param Collection<int, TenantSchemaDeployment> $deployments */
    private function archive(Tenant $tenant, Collection $deployments): bool
    {
        foreach ($deployments as $deployment) {
            $deployment->update(['status' => DeploymentStatus::CANCELLED, 'ended_at' => now()]);
        }

        $tenant->forceFill(['status' => StatusEnum::DELETED, 'deleted_at' => now(), 'over_quota_since_at' => null])->save();

        return true;
    }

    /** @param Collection<int, TenantSchemaDeployment> $deployments */
    private function suspend(Tenant $tenant, Collection $deployments): bool
    {
        if ($deployments->isNotEmpty() || ! $this->isProvisioned($tenant)
            || in_array($tenant->status, [StatusEnum::PROVISIONING_FAILED, StatusEnum::DELETED], true)) {
            $this->fail('tenant', 'Cette boutique n’est pas encore préparée.');
        }

        if ($tenant->status === StatusEnum::SUSPENDED) {
            return false;
        }

        $tenant->forceFill(['status' => StatusEnum::SUSPENDED, 'over_quota_since_at' => null])->save();

        return true;
    }

    /**
     * @param  Collection<int, Tenant>  $shops
     * @param  Collection<int, TenantSchemaDeployment>  $deployments
     */
    private function activate(User $actor, User $owner, Collection $shops, Tenant $tenant, Collection $deployments, ?string $reason): bool
    {
        if (! in_array($tenant->status, self::ACTIVATABLE_STATUSES, true)) {
            $this->fail('tenant', 'L’activation initiale est automatique après la préparation technique.');
        }

        if ($deployments->isNotEmpty()) {
            $this->fail('tenant', 'Terminez la préparation technique avant l’activation.');
        }

        $this->assertOwnerEligible($owner, requireVerifiedEmail: false);
        $this->profiles->assertPrepared($tenant, $owner);

        // $tenant appartient à $shops : rebalance() le sauvegarde avec les autres boutiques.
        $tenant->status = StatusEnum::ACTIVE;
        $this->rebalance($actor, $owner, $shops, $tenant, $reason);

        return true;
    }

    private function isProvisioned(Tenant $shop): bool
    {
        return filled($shop->schema_version) && $shop->provisioned_at !== null;
    }

    private function isOwnerEligible(User $owner, bool $requireVerifiedEmail = true): bool
    {
        return ! $owner->trashed()
            && $owner->status === UserStatus::ACTIVE
            && ! $this->access->isStaff($owner)
            && (! $requireVerifiedEmail || $owner->email_verified_at !== null)
            && $owner->legal_verification_status === VerificationStatusEnum::VERIFIED
            && $owner->legal_verified_at !== null
            && $owner->legal_profile_version !== null;
    }

    private function assertOwnerEligible(User $owner, bool $requireVerifiedEmail = true): void
    {
        if (! $this->isOwnerEligible($owner, $requireVerifiedEmail)) {
            $this->fail('tenant', 'Le propriétaire doit être un commerçant actif avec son e-mail et son dossier professionnel vérifiés.');
        }
    }

    private function shopsGrant(Subscription $subscription, bool $required = true): ?PlanFeature
    {
        if (! Subscription::whereKey($subscription->id)
            ->whereIn('status', [\App\Enums\Central\Subscriptions\StatusEnum::ACTIVE, \App\Enums\Central\Subscriptions\StatusEnum::TRIAL])
            ->currentlyEffective()->exists()) {
            return null;
        }

        $query = Feature::where('code', Feature::SHOPS_CODE)->active();
        $feature = $required ? $query->firstOrFail() : $query->first();

        if ($feature === null) {
            return null;
        }

        return PlanFeature::where('plan_id', $subscription->plan_id)
            ->where('feature_id', $feature->id)->lockForUpdate()->first();
    }

    /** @param Collection<int, Tenant> $shops */
    private function rebalance(?User $actor, User $owner, Collection $shops, ?Tenant $requested, ?string $reason): void
    {
        $grant = $this->shopsGrant($this->subscriptions->ensure($owner, $actor));

        if ($grant === null || ! $grant->is_active) {
            $this->fail('tenant', 'L’offre applicable ne permet pas d’activer une boutique.');
        }

        $eligible = $this->eligibleShops($shops);

        if ($shops->contains(fn (Tenant $shop): bool => $shop->status === StatusEnum::ACTIVE && ! $eligible->contains('id', $shop->id))) {
            $this->fail('tenant', 'Une boutique active a une préparation technique incomplète.');
        }

        $selected = $eligible->where('status', StatusEnum::ACTIVE);
        if ($requested !== null && $grant->limit !== null && $selected->count() > $grant->limit) {
            $this->fail('tenant', 'Le quota de boutiques actives est atteint.');
        }

        if ($requested !== null && ! $selected->contains('id', $requested->id)) {
            $this->fail('tenant', 'Le quota est atteint. Modifiez les priorités pour choisir les boutiques actives.');
        }

        foreach ($selected as $shop) {
            $this->profiles->assertPrepared($shop, $owner);
        }

        $this->saveQuotaSelection($actor, $eligible, $selected, $requested, $reason);
    }

    /** @param Collection<int, Tenant> $shops
     * @return Collection<int, Tenant>
     */
    private function eligibleShops(Collection $shops): Collection
    {
        $busy = TenantSchemaDeployment::whereIn('tenant_id', $shops->pluck('id'))
            ->whereIn('status', self::OPEN_DEPLOYMENT)->lockForUpdate()->pluck('tenant_id');

        return $shops->filter(fn (Tenant $shop): bool => in_array($shop->status, self::QUOTA_STATUSES, true)
            && $this->isProvisioned($shop) && ! $busy->contains($shop->id))
            ->sortBy(fn (Tenant $shop): array => [
                $shop->activation_priority === null ? 1 : 0,
                $shop->activation_priority ?? PHP_INT_MAX,
                $shop->is_primary ? 0 : 1,
                $shop->created_at->timestamp,
                $shop->uuid,
            ])->values();
    }

    /** @param Collection<int, Tenant> $eligible
     * @param  Collection<int, Tenant>  $selected
     */
    private function saveQuotaSelection(?User $actor, Collection $eligible, Collection $selected, ?Tenant $requested, ?string $reason): void
    {
        foreach ($eligible as $shop) {
            $before = $shop->status;
            $status = $selected->contains('id', $shop->id) ? StatusEnum::ACTIVE : StatusEnum::OVER_QUOTA;

            $shop->status = $status;
            $shop->over_quota_since_at = $status === StatusEnum::OVER_QUOTA ? ($shop->over_quota_since_at ?? now()) : null;

            if (! $shop->isDirty()) {
                continue;
            }

            $shop->save();

            if ($requested?->id !== $shop->id) {
                $this->audit($actor, $shop, 'tenant_quota_rebalanced', [
                    'before' => ['status' => $before->value],
                    'after' => ['status' => $status->value],
                    'reason' => $reason,
                ], 'Choix des boutiques actives sous quota mis à jour.');
            }
        }
    }

    /** @param array<string, mixed> $properties */
    private function audit(?User $actor, Tenant $tenant, string $event, array $properties, string $description): void
    {
        activity()->causedBy($actor)->performedOn($tenant)->event($event)
            ->withProperties($properties)
            ->log($description);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
