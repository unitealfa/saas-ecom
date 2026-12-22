<?php

namespace Database\Seeders\Central;

use App\Enums\Central\Features\PeriodEnum;
use App\Enums\Central\Features\QuotaScopeEnum;
use App\Enums\Central\Features\ValueTypeEnum;
use App\Models\Central\Features\Feature;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Registers commercial entitlements only; no plan or subscription is changed. */
final class LandingPageQuotaFeatureSeeder extends Seeder
{
    public function run(): void
    {
        if (tenancy()->initialized) {
            throw new LogicException('Les quotas des pages de vente se créent uniquement en contexte central.');
        }

        DB::transaction(function (): void {
            foreach ([
                Feature::LANDING_PAGES_CODE => ['Nombre de Landing Pages par boutique', 'pages'],
                Feature::LANDING_PAGES_PER_PRODUCT_CODE => ['Nombre de Landing Pages par produit', 'pages par produit'],
                Feature::LANDING_PAGE_URLS_CODE => ['Nombre d’adresses par Landing Page', 'adresses par page'],
            ] as $code => [$name, $unit]) {
                $feature = Feature::withTrashed()->firstOrCreate(['code' => $code], [
                    'name' => $name,
                    'unit' => $unit,
                    'value_type' => ValueTypeEnum::QUANTITY,
                    'quota_scope' => QuotaScopeEnum::TENANT,
                    'period' => PeriodEnum::LIFETIME,
                ]);
                if ($feature->wasRecentlyCreated) {
                    $feature->forceFill(['is_active' => true])->save();
                }
                if ($feature->trashed() || ! $feature->is_active
                    || $feature->value_type !== ValueTypeEnum::QUANTITY
                    || $feature->quota_scope !== QuotaScopeEnum::TENANT
                    || $feature->period !== PeriodEnum::LIFETIME) {
                    throw new LogicException('Configuration commerciale incompatible : '.$code);
                }
            }
        }, 3);
    }
}
