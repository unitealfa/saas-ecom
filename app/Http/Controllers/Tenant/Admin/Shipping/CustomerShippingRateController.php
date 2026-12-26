<?php

namespace App\Http\Controllers\Tenant\Admin\Shipping;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Shipping\SaveCustomerShippingRateRequest;
use App\Models\Tenant\Shipping\CustomerShippingRate;
use App\Services\Central\Geography\GeographyCatalog;
use App\Services\Tenant\Shipping\CustomerShippingRates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class CustomerShippingRateController extends Controller
{
    public function index(Request $request, GeographyCatalog $geography)
    {
        Gate::forUser($request->user('tenant'))->authorize('viewAny', CustomerShippingRate::class);
        $options = $geography->shopAddressOptions();
        $province = $request->query('province_uuid');
        abort_unless($province === null || (is_string($province) && collect($options['provinces'])->contains('uuid', $province)), 404);
        $rates = DB::connection('tenant')->table('shipping_rates')->where('record_type', 1)->where('delivery_mode', 1)
            ->where('service_type', 1)->where('is_active', true)->whereNull('deleted_at')
            ->when($province !== null, fn ($query) => $query->where('province_uuid', $province))
            ->orderBy('province_uuid')->orderBy('municipality_uuid')->paginate(20)->withQueryString();
        $canUpdate = Gate::forUser($request->user('tenant'))->allows('update', CustomerShippingRate::class);
        return view('tenant.pages.admin.shipping.rates', compact('rates', 'options', 'province', 'canUpdate'));
    }

    public function store(SaveCustomerShippingRateRequest $request, CustomerShippingRates $rates)
    {
        $rates->save($request->user('tenant'), $request->validated());
        return to_route('tenant.admin.shipping.rates.index')
            ->with('status', $request->validated('action') === 'remove' ? 'Tarif de livraison désactivé.' : 'Tarif de livraison enregistré.');
    }
}
