<?php

namespace App\Services\Central\Plans;

use App\Enums\Central\Subscriptions\StatusEnum;
use App\Enums\Central\Tenants\StatusEnum as TenantStatus;
use App\Enums\Central\Users\StatusEnum as UserStatus;
use App\Enums\VerificationStatusEnum;
use App\Models\Central\Audit\Activity;
use App\Models\Central\Features\Feature;
use App\Models\Central\Plans\Plan;
use App\Models\Central\Plans\PlanFeature;
use App\Models\Central\Subscriptions\Subscription;
use App\Models\Central\Tenants\Tenant;
use App\Models\Central\Users\User;
use App\Services\Central\Authorization\CentralUserAccess;
use App\Services\Central\Subscriptions\DefaultSubscription;
use App\Services\Central\Tenants\LocalDemoRuntime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use LogicException;

/** Private inactive/non-public local plan, using actual plan_features, never a quota bypass. */
final class LocalDemoLandingPlan
{
    public const string CODE = 'local-demo-landing-v1';

    private const string OWNER = 'b8d2d152-f6c5-4b9b-88de-17677e295d2a';

    private const array LEGACY_SHOPS = [
        'demo-atlas' => '829911e2-f819-43f3-8254-b53a740bf4ad',
        'demo-nova' => 'c65d189e-99c8-4ec3-9c27-43a862d1c3df',
    ];

    private const string LEGACY_RECEIPT = 'local_storefront_demo_v1_completed';

    private const string ASSIGNMENT_RECEIPT = 'local_demo_landing_plan_assigned';

    // Quotas réservés à l’offre privée de démonstration.
    private const array LIMITS = [
        Feature::SHOPS_CODE => 2,
        Feature::PRODUCTS_CODE => 30,
        Feature::TEAM_CUSTOM_ROLES_CODE => 3,
        Feature::TEAM_MEMBERS_CODE => 2,
        Feature::CART_LIFETIME_CODE => 30,
        Feature::DOMAINS_CODE => 2,
        Feature::LANDING_PAGES_CODE => 3,
        Feature::LANDING_PAGE_URLS_CODE => 2,
    ];

    /**
     * Read-only identity proof. Older seeders could adopt an existing account,
     * whose immutable UUID is not the reserved UUID used for new fixtures.
     */
    public static function recognizesOwner(User $owner): bool
    {
        if (tenancy()->initialized || ! $owner->exists || $owner->trashed()
            || $owner->status !== UserStatus::ACTIVE || ! $owner->hasVerifiedEmail()
            || $owner->legal_verification_status !== VerificationStatusEnum::VERIFIED
            || $owner->legal_verified_at === null || $owner->legal_profile_version === null
            || app(CentralUserAccess::class)->isStaff($owner)) {
            return false;
        }
        if ($owner->uuid === self::OWNER) {
            return true;
        }
        // Never infer a legacy owner's identity merely from an email or shop name.
        if (! Activity::forSubject($owner)->where('log_name', 'central')->where('event', self::LEGACY_RECEIPT)->exists()) {
            return false;
        }
        foreach (self::LEGACY_SHOPS as $slug => $key) {
            if (! Tenant::where('user_id', $owner->id)->where('slug', $slug)->where('creation_key', $key)
                ->where('status', TenantStatus::ACTIVE)->whereNotNull('provisioned_at')->exists()) {
                return false;
            }
        }

        return true;
    }

    public static function isDedicatedSubscription(User $owner, Subscription $subscription): bool
    {
        return LocalDemoRuntime::verified()
            && $subscription->user_id === $owner->id && $subscription->isFree()
            && $subscription->plan?->code === self::CODE && ! $subscription->plan->trashed()
            && ! $subscription->plan->is_default && ! $subscription->plan->is_active
            // The assignment itself proves admission, even if a demo shop is later edited.
            && Activity::forSubject($subscription)->where('log_name', 'central')->where('event', self::ASSIGNMENT_RECEIPT)->exists();
    }

    public function ensure(User $owner): Subscription
    {
        if (! LocalDemoRuntime::verified(provisioning: true)) {
            throw new LogicException('Offre de démonstration réservée au provisioning DEV/STABLE local vérifié.');
        }
        return DB::transaction(function () use ($owner): Subscription {
            $owner = User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
            if (! self::recognizesOwner($owner)) {
                throw new LogicException('Identité de démonstration non reconnue : UUID réservé ou ancien reçu avec les deux boutiques réservées requis. Aucune offre modifiée.');
            }
            $current = Subscription::where('user_id', $owner->id)
                ->whereIn('status', [StatusEnum::ACTIVE, StatusEnum::TRIAL])->currentlyEffective()
                ->lockForUpdate()->sole();
            $base = app(FreePlanCatalog::class)->current();
            if (self::isDedicatedSubscription($owner, $current)) {
                if (! $this->hasGrants($current->plan)) {
                    throw new LogicException('Offre de démonstration modifiée. Aucune réécriture automatique.');
                }
                return $current;
            }
            if ($current->plan_id !== $base->id || ! $current->isFree()
                || $current->subscription_request_id !== null
                || $current->installments()->exists()
                || Subscription::where('user_id', $owner->id)->where('status', StatusEnum::SCHEDULED)->exists()
                || DB::table('merchant_quota_choices')->where('user_id', $owner->id)->exists()) {
                throw new LogicException('Abonnement de démonstration non éligible. Historique et offre inchangés.');
            }
            if ($this->hasGrants($base)) {
                return $current;
            }
            // Never change the global default plan or an existing plan version.
            if (Plan::withTrashed()->where('code', self::CODE)->exists()) {
                throw new LogicException('Code offre de démonstration déjà réservé. Aucune donnée écrasée.');
            }
            $plan = Plan::create([
                'code' => self::CODE, 'version' => 1, 'name' => 'Démonstration locale — Landing Pages',
                'description' => 'Offre privée du compte fictif AYDRA, non commercialisée.',
                'monthly_price' => '0.00', 'annual_price' => '0.00', 'is_active' => false,
            ]);
            $landing = Feature::whereIn('code', array_keys(self::LIMITS))->where('is_active', true)->get()->keyBy('id');
            if ($landing->count() !== count(self::LIMITS)) {
                throw new LogicException('Référentiel des quotas de démonstration incomplet.');
            }
            $source = $base->features()->orderBy('id')->lockForUpdate()->get();
            foreach ($source as $grant) {
                if ($landing->has($grant->feature_id)) {
                    continue;
                }
                PlanFeature::create(['plan_id' => $plan->id, 'feature_id' => $grant->feature_id,
                    'is_active' => $grant->is_active, 'limit' => $grant->limit]);
            }
            foreach ($landing as $feature) {
                $prior = $source->firstWhere('feature_id', $feature->id);
                $limit = $prior?->is_active && $prior->limit === null ? null
                    : max(self::LIMITS[$feature->code], $prior?->is_active ? (int) $prior->limit : 0);
                PlanFeature::create(['plan_id' => $plan->id, 'feature_id' => $feature->id,
                    'is_active' => true, 'limit' => $limit]);
            }
            if (! $this->hasGrants($plan)) {
                throw new LogicException('Offre démo non vérifiée.');
            }
            $defaults = app(DefaultSubscription::class);
            $defaults->endSource($current);
            $next = $defaults->createDefaultSubscription($owner, null, $current, $plan);
            activity('central')->performedOn($next)->event(self::ASSIGNMENT_RECEIPT)
                ->withProperties(['previous_subscription_uuid' => $current->uuid, 'plan_uuid' => $plan->uuid])
                ->log('Offre privée de démonstration attribuée, ancien abonnement conservé dans l’historique.');
            Event::dispatch(DefaultSubscription::EFFECTIVE_CHANGED, [$owner, $next, $owner]);

            return $next;
        }, 3);
    }

    private function hasGrants(Plan $plan): bool
    {
        foreach (self::LIMITS as $code => $minimum) {
            $grant = $plan->features()->where('is_active', true)
                ->whereHas('feature', fn ($query) => $query->where('code', $code)->where('is_active', true))->first();
            if ($grant === null || ($grant->limit !== null && $grant->limit < $minimum)) {
                return false;
            }
        }
        return true;
    }
}
