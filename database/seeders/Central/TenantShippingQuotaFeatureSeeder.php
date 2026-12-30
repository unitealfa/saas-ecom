<?php

namespace Database\Seeders\Central;

use App\Enums\Central\Features\PeriodEnum;
use App\Enums\Central\Features\QuotaScopeEnum;
use App\Enums\Central\Features\ValueTypeEnum;
use App\Models\Central\Features\Feature;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

final class TenantShippingQuotaFeatureSeeder extends Seeder
{
    public function run(): void
    {
        if (tenancy()->initialized) {
            throw new LogicException('Les quotas de livraison se créent uniquement en contexte central.');
        }

        DB::transaction(function (): void {
            foreach ([
                Feature::SHIPPING_CARRIERS_CODE => ['Transporteurs d’entreprise par boutique', 'transporteurs'],
                Feature::SHIPPING_PRIVATE_COURIERS_CODE => ['Livreurs privés par boutique', 'livreurs'],
            ] as $code => [$name, $unit]) {
                $feature = Feature::withTrashed()->firstOrCreate(
                    ['code' => $code],
                    ['name' => $name, 'value_type' => ValueTypeEnum::QUANTITY,
                        'quota_scope' => QuotaScopeEnum::TENANT, 'period' => PeriodEnum::LIFETIME, 'unit' => $unit],
                );
                if ($feature->wasRecentlyCreated) {
                    $feature->forceFill(['is_active' => true])->save();
                }
                if ($feature->trashed() || ! $feature->is_active
                    || $feature->value_type !== ValueTypeEnum::QUANTITY
                    || $feature->quota_scope !== QuotaScopeEnum::TENANT
                    || $feature->period !== PeriodEnum::LIFETIME) {
                    throw new LogicException("La fonctionnalité commerciale {$code} est incompatible.");
                }
            }
        }, 3);
    }
}
