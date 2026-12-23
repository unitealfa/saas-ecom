<?php

namespace Database\Seeders\Central;

use App\Enums\Central\Features\PeriodEnum;
use App\Enums\Central\Features\QuotaScopeEnum;
use App\Enums\Central\Features\ValueTypeEnum;
use App\Models\Central\Features\Feature;
use App\Models\Central\Plans\Plan;
use App\Models\Central\Plans\PlanFeature;
use App\Services\Central\Plans\FreePlanCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

class FreePlanSeeder extends Seeder
{
    public function run(): void
    {
        if (tenancy()->initialized) {
            throw new LogicException('The free plan belongs to the central context.');
        }

        DB::transaction(function (): void {
            // Un choix explicite de l’administrateur reste prioritaire sur le seed initial.
            $default = Plan::where('is_default', true)->lockForUpdate()->first();
            if ($default !== null && $default->code !== 'free') {
                return;
            }
            // Fonctionnalité : nombre de boutiques par propriétaire.
            $feature = Feature::withTrashed()->firstOrCreate(
                ['code' => Feature::SHOPS_CODE],
                [
                    'name' => 'Nombre de boutiques',
                    'value_type' => ValueTypeEnum::QUANTITY,
                    'quota_scope' => QuotaScopeEnum::OWNER,
                    'period' => PeriodEnum::LIFETIME,
                ]
            );

            if ($feature->wasRecentlyCreated) {
                $feature->forceFill(['is_active' => true])->save();
            }

            if (
                $feature->trashed()
                || $feature->value_type !== ValueTypeEnum::QUANTITY
                || $feature->quota_scope !== QuotaScopeEnum::OWNER
                || $feature->period !== PeriodEnum::LIFETIME
                || ! $feature->is_active
            ) {
                throw new LogicException(
                    'The shops feature must be an active owner quota.'
                );
            }

            $plans = Plan::withTrashed()->orderBy('id')->lockForUpdate()->get();
            $features = Feature::where('is_active', true)->orderBy('id')->lockForUpdate()->get();
            if ($plans->where('code', 'free')->isNotEmpty() && $plans->where('code', 'free')->every(fn (Plan $item): bool => $item->trashed())) {
                throw new LogicException('The archived free plan identity cannot be recreated.');
            }
            $latestVersion = $plans->where('code', 'free')->max('version');
            $current = $plans->first(fn (Plan $item): bool => (bool) $item->is_default);
            // Landing entitlements are opt-in: preserve explicit grants, never auto-grant them.
            $manualIds = $features->whereIn('code', [Feature::LANDING_PAGES_CODE, Feature::LANDING_PAGE_URLS_CODE, Feature::LANDING_PAGES_PER_PRODUCT_CODE])->pluck('id');
            $manualGrants = $current !== null && $current->code === 'free'
                ? $current->features()->whereIn('feature_id', $manualIds)->orderBy('feature_id')->lockForUpdate()->get()->keyBy('feature_id')
                : collect();
            $features = $features->reject(fn (Feature $item): bool => $manualIds->contains($item->id) && ! $manualGrants->has($item->id));
            if ($current !== null && $current->code === 'free' && $current->name === 'Gratuit complet'
                && $current->is_active && ! $current->trashed()
                && $current->monthly_price === '0.00' && $current->annual_price === '0.00') {
                $grants = $current->features()->orderBy('feature_id')->lockForUpdate()->get();
                if ($grants->count() === $features->count()
                    && $grants->every(fn (PlanFeature $grant): bool => $features->contains('id', $grant->feature_id)
                        && ($manualIds->contains($grant->feature_id) || ($grant->is_active && $grant->limit === ($grant->feature_id === $feature->id ? 2 : null))))) {
                    return;
                }
            }

            $plan = Plan::create([
                'code' => 'free',
                'version' => ($latestVersion ?? 0) + 1,
                'name' => 'Gratuit complet',
                'description' => 'Toutes les fonctionnalités commerciales actives.',
                'monthly_price' => '0.00',
                'annual_price' => '0.00',
                'is_active' => false,
            ]);

            foreach ($features as $item) {
                $manual = $manualGrants->get($item->id);
                PlanFeature::create(['plan_id' => $plan->id, 'feature_id' => $item->id,
                    'is_active' => $manual instanceof PlanFeature ? $manual->is_active : true,
                    'limit' => $manual instanceof PlanFeature ? $manual->limit : ($item->code === Feature::SHOPS_CODE ? 2 : null)]);
            }
            if ($current !== null) {
                $current->forceFill(['is_default' => null])->save();
            }
            foreach ($plans->where('code', 'free')->where('is_active', true) as $previous) {
                $previous->forceFill(['is_active' => false])->save();
            }
            $plan->forceFill(['is_active' => true, 'is_default' => true])->save();
            app(FreePlanCatalog::class)->current();
            activity('central')->performedOn($plan)->event('free_plan_complete_created')
                ->withProperties(['previous_plan_uuid' => $current?->uuid, 'version' => $plan->version])
                ->log('Nouvelle version du plan gratuit par défaut créée.');
        }, 3);
    }
}
