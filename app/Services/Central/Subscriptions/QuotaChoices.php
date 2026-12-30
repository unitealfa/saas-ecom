<?php

namespace App\Services\Central\Subscriptions;

use App\Models\Central\Subscriptions\Subscription;
use App\Models\Central\Tenants\Tenant;
use App\Models\Central\Users\User;
use App\Services\Central\Tenants\TenantProfileProjection;
use App\Services\Central\Tenants\TenantStatusService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * @phpstan-type PendingQuotaChoice \stdClass&object{stage: string, selections: string, version: int, source_subscription_id: int, target_subscription_id: int|null, target_plan_id: int, user_id: int}
 */
final class QuotaChoices
{
    private const STAGES = ['shops', 'roles', 'members', 'products', 'carriers', 'private_couriers', 'confirm'];

    public function __construct(private readonly QuotaResources $resources) {}

    /** Called before a transition while holding the owner lock. */
    public function defer(User $owner, Subscription $source, int $targetPlanId, ?Subscription $target = null): bool
    {
        if (tenancy()->initialized || DB::transactionLevel() === 0 || $source->user_id != $owner->id
            || ($target && ($target->user_id != $owner->id || $target->plan_id != $targetPlanId))) {
            throw new LogicException('Invalid quota transition context.');
        }
        $existing = DB::table('merchant_quota_choices')->where('user_id', $owner->id)->lockForUpdate()->first();
        if ($existing) {
            if ($existing->target_plan_id != $targetPlanId || $existing->target_subscription_id != $target?->id) {
                throw ValidationException::withMessages(['subscription' => 'Terminez d’abord le choix des quotas en cours.']);
            }

            return true;
        }
        app(TenantStatusService::class)->prepareQuotaShops($owner);

        $shops = [];
        foreach (array_slice(self::STAGES, 0, -1) as $stage) {
            foreach ($this->resources->groups($owner, $targetPlanId, $stage, $shops, true) as $group) {
                $enabled = array_keys(array_filter($group['items'], fn ($item) => $item['enabled']));
                if ($group['limit'] !== null && count($enabled) > $group['limit']) {
                    DB::table('merchant_quota_choices')->insert([
                        'user_id' => $owner->id, 'source_subscription_id' => $source->id,
                        'target_subscription_id' => $target?->id, 'target_plan_id' => $targetPlanId,
                        'stage' => 'shops', 'selections' => '{}', 'version' => random_int(1, 1000000000),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);

                    return true;
                }
                if ($stage === 'shops') {
                    $shops = $enabled;
                }
            }
        }

        return false;
    }

    /** @return array{stage: string, version: int, groups: array<string, mixed>} */
    public function page(User $owner): array
    {
        return DB::transaction(function () use ($owner) {
            $pending = $this->pending($owner);
            $saved = json_decode($pending->selections, true, flags: JSON_THROW_ON_ERROR);
            $groups = $pending->stage === 'confirm' ? [] : $this->groups($owner, $pending, $saved, $pending->stage);

            return ['stage' => $pending->stage, 'version' => $pending->version, 'groups' => $groups];
        });
    }

    /** @phpstan-impure */
    private function hasPendingChoice(User $owner): bool
    {
        return DB::table('merchant_quota_choices')->where('user_id', $owner->id)->exists();
    }

    public function restore(User $owner): void
    {
        DB::transaction(function () use ($owner) {
            abort_if(tenancy()->initialized, 403);
            $owner = User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($owner)->authorize('purchase', Subscription::class);
            if (DB::table('merchant_quota_choices')->where('user_id', $owner->id)->exists()) {
                return;
            }
            $current = app(DefaultSubscription::class)->ensure($owner);
            if ($this->hasPendingChoice($owner)) {
                return;
            }
            $shops = [];
            foreach (array_slice(self::STAGES, 0, -1) as $stage) {
                foreach ($this->resources->groups($owner, $current->plan_id, $stage, $shops) as $group) {
                    $enabled = array_filter($group['items'], fn ($item) => $item['enabled']);
                    if ($group['limit'] !== 0 && count($enabled) < count($group['items'])) {
                        DB::table('merchant_quota_choices')->insert([
                            'user_id' => $owner->id, 'source_subscription_id' => $current->id,
                            'target_subscription_id' => $current->id, 'target_plan_id' => $current->plan_id,
                            'stage' => 'shops', 'version' => random_int(1, 1000000000),
                            'selections' => '{}', 'created_at' => now(), 'updated_at' => now(),
                        ]);

                        return;
                    }
                    if ($stage === 'shops') {
                        $shops = array_keys($enabled);
                    }
                }
            }
            throw ValidationException::withMessages(['choices' => 'Aucun élément hors quota à réactiver avec cette offre.']);
        }, 3);
    }

    /** @param array<array-key, mixed> $choices */
    public function save(User $owner, int $version, array $choices): void
    {
        DB::transaction(function () use ($owner, $version, $choices) {
            $pending = $this->pending($owner, $version);
            abort_if($pending->stage === 'confirm', 409);
            $saved = json_decode($pending->selections, true, flags: JSON_THROW_ON_ERROR);
            $groups = $this->groups($owner, $pending, $saved, $pending->stage);
            $normalized = $this->validateChoices($groups, $choices);
            $saved[$pending->stage] = ['keep' => $normalized, 'snapshot' => $this->snapshot($groups)];
            $position = array_search($pending->stage, self::STAGES, true);

            if ($position === false || ! isset(self::STAGES[$position + 1])) {
                throw new LogicException('Invalid quota selection stage.');
            }

            $nextStage = self::STAGES[$position + 1];
            DB::table('merchant_quota_choices')->where('user_id', $owner->id)->update([
                'selections' => json_encode($saved, JSON_THROW_ON_ERROR), 'version' => $version + 1,
                'stage' => $nextStage, 'updated_at' => now(),
            ]);
        }, 3);
    }

    public function restart(User $owner, int $version): void
    {
        DB::transaction(function () use ($owner, $version) {
            $this->pending($owner, $version);
            DB::table('merchant_quota_choices')->where('user_id', $owner->id)->update([
                'stage' => 'shops', 'version' => $version + 1, 'selections' => '{}', 'updated_at' => now(),
            ]);
        });
    }

    public function finish(User $owner, int $version): void
    {
        DB::transaction(function () use ($owner, $version) {
            $pending = $this->pending($owner, $version);
            abort_unless($pending->stage === 'confirm', 409);
            $saved = json_decode($pending->selections, true, flags: JSON_THROW_ON_ERROR);
            $all = [];
            foreach (array_slice(self::STAGES, 0, -1) as $stage) {
                $groups = $this->groups($owner, $pending, $saved, $stage, true);
                if ($saved[$stage]['snapshot'] !== $this->snapshot($groups)) {
                    throw ValidationException::withMessages(['choices' => 'Les quotas ou les éléments ont changé. Recommencez la sélection.']);
                }
                $this->validateChoices($groups, $saved[$stage]['keep']);
                $all[$stage] = $groups;
            }
            $selectedShops = $saved['shops']['keep']['owner'] ?? [];
            foreach (Tenant::where('user_id', $owner->id)->whereIn('uuid', $selectedShops)->lockForUpdate()->get() as $shop) {
                if (! $shop instanceof Tenant) {
                    throw new LogicException('Invalid quota shop.');
                }
                app(TenantProfileProjection::class)->assertPrepared($shop, $owner);
            }
            foreach (array_slice(self::STAGES, 0, -1) as $stage) {
                $this->resources->apply($owner, $stage, $all[$stage], $saved[$stage]['keep']);
            }
            $this->resources->clamp($owner, $pending->target_plan_id, $saved['shops']['keep']['owner'] ?? []);
            DB::table('merchant_quota_choices')->where('user_id', $owner->id)->delete();
            app(QuotaActivation::class)->finish($owner, $pending);
            activity('central')->causedBy($owner)->event('merchant_quota_choices_applied')
                ->withProperties(['source_subscription_id' => $pending->source_subscription_id, 'target_plan_id' => $pending->target_plan_id])
                ->log('Choix de quotas appliqués.');
        }, 3);
    }

    /**
     * @param  PendingQuotaChoice  $pending
     * @param  array<string, mixed>  $saved
     * @return array<string, mixed>
     */
    private function groups(User $owner, object $pending, array $saved, string $stage, bool $lock = false): array
    {
        return $this->resources->groups($owner, $pending->target_plan_id, $stage, $saved['shops']['keep']['owner'] ?? [], $lock);
    }

    /** @return PendingQuotaChoice */
    private function pending(User $owner, ?int $version = null): object
    {
        abort_if(tenancy()->initialized, 403);
        $owner = User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
        Gate::forUser($owner)->authorize('purchase', Subscription::class);
        $row = DB::table('merchant_quota_choices')->where('user_id', $owner->id)->lockForUpdate()->first();
        abort_unless($row !== null, 404);
        abort_if($version !== null && $version !== (int) $row->version, 409);

        /** @var PendingQuotaChoice $row */
        return $row;
    }

    /** @param array<string, mixed> $groups */
    private function snapshot(array $groups): string
    {
        $snapshot = [];
        foreach ($groups as $key => $group) {
            $enabled = array_map(fn ($item) => (bool) $item['enabled'], $group['items']);
            ksort($enabled);
            $snapshot[$key] = [$group['limit'], $enabled];
        }
        ksort($snapshot);

        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $groups
     * @param  array<array-key, mixed>  $choices
     * @return array<array-key, mixed>
     */
    private function validateChoices(array $groups, array $choices): array
    {
        if (array_diff_key($choices, $groups)) {
            throw ValidationException::withMessages(['choices' => 'Boutique non autorisée.']);
        }
        foreach ($groups as $key => $group) {
            $keep = $choices[$key] ?? [];
            if (! is_array($keep) || ! array_is_list($keep) || count(array_filter($keep, 'is_string')) !== count($keep)
                || array_diff($keep, array_keys($group['items'])) || count(array_unique($keep)) !== count($keep)
                || ($group['limit'] !== null && count($keep) > $group['limit'])) {
                throw ValidationException::withMessages(['choices' => 'Sélection invalide ou supérieure à la limite.']);
            }
            $choices[$key] = $keep;
        }

        return $choices;
    }
}
