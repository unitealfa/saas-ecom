<?php

namespace App\Http\Controllers\Tenant\Admin\Shipping;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Shipping\SaveCustomerShippingRateRequest;
use App\Http\Requests\Tenant\Shipping\SaveShopCarrierSelectionRequest;
use App\Models\Tenant\Shipping\CustomerShippingRate;
use App\Services\Central\Geography\GeographyCatalog;
use App\Services\Central\Shipping\ShippingRateCatalog;
use App\Services\Tenant\Shipping\CustomerShippingRates;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class CustomerShippingRateController extends Controller
{
    public function index(Request $request, GeographyCatalog $geography, ShippingRateCatalog $referenceRates,
        CustomerShippingRates $shopCarriers): View
    {
        Gate::forUser($request->user('tenant'))->authorize('viewAny', CustomerShippingRate::class);
        $options = $geography->shopAddressOptions();
        $province = $request->query('province_uuid');
        abort_unless($province === null || (is_string($province) && collect($options['provinces'])->contains('uuid', $province)), 404);
        $rates = DB::connection('tenant')->table('shipping_rates')->select([
            'uuid', 'province_uuid', 'municipality_uuid', 'amount',
        ])->where('record_type', 1)->where('delivery_mode', 1)
            ->where('service_type', 1)->where('is_active', true)->whereNull('deleted_at')
            ->when($province !== null, fn ($query) => $query->where('province_uuid', $province))
            ->orderBy('province_uuid')->orderBy('municipality_uuid')->paginate(20)->withQueryString();
        $canUpdate = Gate::forUser($request->user('tenant'))->allows('update', CustomerShippingRate::class);
        $carriers = $shopCarriers->carrierOptions();
        $carrierRateGroups = [];
        $carriersWithoutRates = [];
        foreach ($carriers as $carrier) {
            if (! $carrier['selected']) {
                continue;
            }

            $rows = array_values(array_filter(
                $referenceRates->forCarrier($carrier['uuid'], $province),
                static fn (array $rate): bool => in_array($rate['service'], ['delivery', 'return'], true),
            ));
            if ($rows === []) {
                $carriersWithoutRates[] = $carrier['name'];

                continue;
            }
            foreach (collect($rows)->groupBy(fn (array $rate): string => $rate['service'].'|'.$rate['delivery_mode']) as $key => $groupedRates) {
                [$service, $deliveryMode] = explode('|', $key, 2);
                $carrierRateGroups[] = [
                    'carrier' => $carrier['name'], 'service' => $service, 'delivery_mode' => $deliveryMode,
                    'rates' => $groupedRates->all(),
                ];
            }
        }
        $referencePageSize = 10;
        $referencePage = min(
            LengthAwarePaginator::resolveCurrentPage('reference_page'),
            max(1, (int) ceil(count($carrierRateGroups) / $referencePageSize)),
        );
        $referenceRatePage = new LengthAwarePaginator(
            array_slice($carrierRateGroups, ($referencePage - 1) * $referencePageSize, $referencePageSize),
            count($carrierRateGroups),
            $referencePageSize,
            $referencePage,
            ['path' => $request->url(), 'query' => $request->except('reference_page'), 'pageName' => 'reference_page'],
        );

        return view('tenant.pages.admin.shipping.rates', compact(
            'rates', 'options', 'province', 'canUpdate', 'carriers', 'carrierRateGroups', 'carriersWithoutRates', 'referenceRatePage',
        ));
    }

    public function store(SaveCustomerShippingRateRequest $request, CustomerShippingRates $rates): RedirectResponse
    {
        $rates->save($request->user('tenant'), $request->validated());

        return to_route('tenant.admin.shipping.rates.index')
            ->with('status', $request->validated('action') === 'remove' ? 'Tarif de livraison désactivé.' : 'Tarif de livraison enregistré.');
    }

    public function updateCarriers(SaveShopCarrierSelectionRequest $request, CustomerShippingRates $rates): RedirectResponse
    {
        $rates->saveCarrierSelection($request->user('tenant'), $request->validated('carriers', []));

        return to_route('tenant.admin.shipping.rates.index')->with('status', 'Transporteurs de la boutique enregistrés.');
    }
}
